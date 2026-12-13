<?php
declare(strict_types=1);

// The library view renders inside this page (Plans > Projects).
require_once __DIR__.'/library_views.php';
require_once __DIR__.'/project_productivity.php';
// The per-project hub is part of the projects section: loading its views here
// means the router reaches them the same way every other projects screen does.
require_once __DIR__.'/project_productivity_views.php';
// The icon set lives on its own so a view that renders without the panel shell
// still has it; see src/icons.php.
require_once __DIR__.'/icons.php';

function ws_assets(): void {
    echo '<link rel="stylesheet" href="/assets/workspace.css?v=74"><script src="/assets/workspace.js?v=80" defer></script><script src="/assets/notebook.js?v=6" defer></script>';
}

// The notebook is a way of editing a .ipynb file, not a second workspace: it
// shares the shell, the project, the plan gates and the styles, and it opens
// because a notebook file was opened. The controls are rendered here with the
// rest of the toolbar so their labels and states follow the same design system
// instead of being assembled by the script.
//
// The layout follows the task's brief: the run controls sit on the right as
// icons with Persian tooltips, the document controls on the left as buttons a
// reader can name without hovering.
function ws_notebook_view(int $id,?array $definition=null): void {
    // Each cell action carries its own glyph beside its label. On a phone the
    // toolbar is a two-column grid of these, so the glyph is what lets a reader
    // scan the row; the label stays for the desktop bar and for assistive tech.
    $action=static fn(string $name,string $label,string $title,string $icon,string $extra=''): string =>
        '<button type="button" class="ws-tool'.$extra.'" data-ws-nb="'.$name.'" data-ws-nb-needs="cell" title="'.h($title).'"><span class="ws-nb-btn__icon" aria-hidden="true">'.panel_icon($icon,18).'</span><span class="ws-nb-btn__text">'.$label.'</span></button>';
    $icon=static fn(string $name,string $title,string $iconName,string $extra=''): string =>
        '<button type="button" class="ws-tool ws-tool--icon'.$extra.'" data-ws-nb="'.$name.'" data-tip="'.h($title).'" aria-label="'.h($title).'" title="'.h($title).'">'.panel_icon($iconName,20).'</button>';
    echo '<section class="ws-notebook" id="ws-notebook" data-ws-notebook data-ws-nb-project="'.$id.'" aria-labelledby="ws-notebook-title" hidden>';
    // The header reads the way the file is named: the notebook's own name sits
    // at the reading end of the row (the left edge of this right-to-left page)
    // and the live kernel state with its run messages sits at the start of it,
    // beside the controls that act on the kernel.
    echo '<header class="ws-nb-head"><div class="ws-nb-side"><div class="ws-nb-kernel" data-ws-nb-kernel-box><span class="ws-nb-kernel__dot" data-ws-nb-dot aria-hidden="true"></span><span class="ws-nb-kernel__state" data-ws-nb-state role="status" aria-live="polite">هسته: خاموش</span><span class="ws-nb-kernel__meta" data-ws-nb-meta></span></div>'
        // Interrupting belongs beside the kernel it interrupts, and it only
        // exists while something is running, so the toolbar stays calm.
        .'<button type="button" class="ws-tool ws-tool--danger" data-ws-nb="interrupt" data-ws-nb-interrupt hidden>توقف اجرا</button>'
        .'<p class="ws-nb-save" data-ws-nb-save role="status" aria-live="polite">در حال بارگذاری نوتبوک…</p></div>'
        .'<div class="ws-nb-title"><h2 id="ws-notebook-title"><span data-ws-nb-name>نوتبوک پایتون</span></h2></div></header>';
    echo '<div class="ws-nb-toolbar" role="toolbar" aria-label="ابزارهای نوتبوک">'
        .'<div class="ws-nb-toolbar__group ws-nb-toolbar__group--run">'
        .$icon('run','اجرای سلول','play',' ws-tool--run')
        .$icon('run-next','اجرای سلول و رفتن به بعدی','play-next')
        .$icon('run-all','اجرای همهٔ سلول‌ها','play-all',' ws-tool--primary')
        .$icon('restart','راه‌اندازی دوبارهٔ هسته','refresh')
        .'</div>'
        .'<div class="ws-nb-toolbar__group ws-nb-toolbar__group--tools">'
        .$action('add-code','+ سلول کد','افزودن سلول کد بعد از سلول انتخاب‌شده','plus')
        .$action('add-markdown','+ سلول متن','افزودن سلول متن بعد از سلول انتخاب‌شده','note')
        .$action('up','↑ بالا','انتقال سلول انتخاب‌شده به بالا','chevron')
        .$action('down','↓ پایین','انتقال سلول انتخاب‌شده به پایین','chevron')
        .$action('type','تبدیل نوع','تغییر سلول انتخاب‌شده بین کد و متن','refresh')
        .$action('remove','حذف سلول','حذف سلول انتخاب‌شده','trash',' ws-tool--danger')
        .$action('clear','پاک‌کردن خروجی','پاک‌کردن خروجی سلول انتخاب‌شده','close')
        .'</div>'
        // The assessment button has exactly one home: the runbar, beside «بازخوانی
        // از سرور», for both plain Python projects and notebooks. Repeating it in
        // the notebook toolbar gave a notebook challenge two buttons.
        .'</div>';
    echo '<p class="ws-nb-empty" data-ws-nb-empty hidden>این نوتبوک هنوز سلولی ندارد؛ با «+ سلول کد» شروع کنید.</p>';
    echo '<div class="ws-nb-cells" data-ws-nb-cells></div>';
    echo '<p class="ws-nb-hint">Ctrl/Cmd+Enter اجرای سلول، Shift+Enter اجرا و رفتن به سلول بعد. ترتیب و متن سلول‌ها خودکار ذخیره می‌شود و فایل با ذخیره یا Ctrl/Cmd+S نوشته می‌شود.</p>';
    echo '</section>';
}

// A topic is written in full in the catalogue; on a card it is a label, so
// the two long names are shown the way learners refer to them.
function ws_topic_label(string $topic): string {
    return match($topic) {
        'Machine Learning' => 'ML',
        'Data Analysis' => 'تحلیل داده',
        default => $topic,
    };
}
function ws_form(string $action): void {
    echo '<form action="/workspace/'.h($action).'" method="post" enctype="multipart/form-data" class="stack-form" data-ws-form><input type="hidden" name="csrf" value="'.h(csrf()).'">';
}
// Lifecycle forms are plain posts on purpose: the server answers with a
// redirect and a flash, so renaming and erasing work with the page's own
// confirmation prompt and need no state kept in the browser.
function ws_lifecycle_form(string $action,array $hidden,string $fields,string $button,string $class,string $confirm=''): void {
    echo '<form class="stack-form" action="'.h(url($action)).'" method="post"><input type="hidden" name="csrf" value="'.h(csrf()).'">';
    foreach ($hidden as $name=>$value) echo '<input type="hidden" name="'.h($name).'" value="'.h((string)$value).'">';
    echo $fields,'<button class="',$class,'"',($confirm!==''?' data-confirm="'.h($confirm).'"':''),'>',$button,'</button></form>';
}
// Renaming and clearing the category are two peer actions under the card, so
// both are drawn as one button each. Rename opens the shared popup; the button
// carries the values the popup needs, so the dialog itself is rendered once.
function ws_rename_form(array $row): void {
    echo '<button type="button" class="pn-btn pn-btn--ghost pn-project__tool" data-pn-rename data-id="'.(int)$row['project_id'].'" data-revision="'.(int)$row['revision'].'" data-title="'.h((string)$row['title']).'">'.panel_icon('pencil',18).'<span>تغییر نام</span></button>';
}

function ws_category_remove_form(array $row,bool $enabled): void {
    echo '<form class="pn-project__clear" action="/workspace/category/assign" method="post" data-ws-form><input type="hidden" name="csrf" value="'.h(csrf()).'"><input type="hidden" name="project_id" value="'.(int)$row['project_id'].'"><input type="hidden" name="category_id" value=""><button class="pn-btn pn-btn--ghost pn-project__tool"'.($enabled?'':' disabled').'>'.panel_icon('close',18).'<span>برداشتن دسته‌بندی</span></button></form>';
}

// One dialog on the page serves every card. The form posts the same fields the
// old inline panel did, and the popup is only opened by the script.
function ws_rename_dialog(): void {
    echo '<dialog class="pp-modal pn-rename" data-pn-rename-dialog aria-labelledby="pn-rename-title"><div class="pp-modal__panel">';
    echo '<header class="pp-modal__head"><div><h2 id="pn-rename-title">تغییر نام پروژه</h2></div><button type="button" class="pp-chip-btn" data-pn-rename-close aria-label="بستن">'.panel_icon('close',20).'</button></header>';
    echo '<form class="pp-modal__body" action="/workspace/rename" method="post"><input type="hidden" name="csrf" value="'.h(csrf()).'"><input type="hidden" name="id" value="" data-pn-rename-id><input type="hidden" name="revision" value="" data-pn-rename-revision>';
    echo '<label class="pp-form-field"><span class="pp-field__label">نام پروژه</span><input name="title" required maxlength="180" value="" autocomplete="off" data-pn-rename-title></label>';
    echo '<footer class="pp-modal__foot"><button type="button" class="pp-btn pp-btn--ghost" data-pn-rename-close>انصراف</button><button class="pp-btn pp-btn--primary">ذخیرهٔ نام</button></footer></form>';
    echo '</div></dialog>';
}
// The plan's active-project ceiling, as a persistent dialog rather than a toast:
// the figures stay on screen until the learner closes them. It is filled from
// the server's own refusal (limit, active, upgrade) by workspace.js, so the
// page holds no second copy of the quota rule.
function ws_limit_dialog(): void {
    echo '<dialog class="pn-limit" data-limit-dialog aria-labelledby="pn-limit-title" aria-describedby="pn-limit-lead"><div class="pn-limit__panel">';
    echo '<header class="pn-limit__head"><span class="pn-limit__icon" aria-hidden="true"><svg viewBox="0 0 24 24" width="22" height="22" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M10.3 3.9 1.8 18.2a2 2 0 0 0 1.7 3h17a2 2 0 0 0 1.7-3L13.7 3.9a2 2 0 0 0-3.4 0Z"/><path d="M12 9v4"/><path d="M12 17h.01"/></svg></span>';
    echo '<div class="pn-limit__heading"><h2 id="pn-limit-title">ظرفیت پروژه‌های فعال پر شده است</h2><p id="pn-limit-lead">همهٔ ظرفیت پروژه‌های فعال پلن فعلی تو در حال استفاده است. برای ساخت پروژهٔ تازه، یکی از پروژه‌های فعال را به سطل بازیافت ببر یا پلن را ارتقا بده.</p></div>';
    echo '<button type="button" class="pn-limit__close" data-limit-close aria-label="بستن">✕</button></header>';
    echo '<div class="pn-limit__meter"><div class="pn-limit__meter-head"><span>پروژه‌های فعال</span><strong data-limit-count>—</strong></div><div class="pn-limit__track" role="img" data-limit-track aria-label="ظرفیت پروژه‌های فعال"><span class="pn-limit__fill" data-limit-fill></span></div><p class="pn-limit__plan" data-limit-plan hidden></p></div>';
    echo '<p class="pn-limit__next">پروژه‌های سطل بازیافت سهمیه را آزاد می‌کنند و هر زمان بخواهی از همان فهرست برمی‌گردند. حذف دائمی هم فقط از سطل بازیافت انجام می‌شود.</p>';
    echo '<div class="pn-limit__actions"><button type="button" class="pn-btn pn-btn--primary" data-limit-dismiss>متوجه شدم</button><a class="pn-btn pn-btn--ghost" data-limit-upgrade href="/courses#plans" hidden>مشاهدهٔ پلن‌ها</a></div>';
    echo '</div></dialog>';
}
/* The mobile filter sheet both pages use. It is a native <dialog>, so Escape,
 * focus trapping and the top layer come from the platform; the script only
 * mirrors the chips into the same controls the desktop bar uses, so both widths
 * run one filtering path. $groups maps a control key to [label, [value=>text]]. */
function ws_filter_sheet(string $id,string $title,string $hint,array $groups): void {
    echo '<dialog class="pn-sheet pn-filter-sheet" id="'.h($id).'" data-filter-sheet aria-labelledby="'.h($id).'-title"><div class="pn-sheet__panel">';
    echo '<header class="pn-sheet__head"><div class="pn-sheet__heading"><h2 id="'.h($id).'-title">'.h($title).'</h2><p>'.h($hint).'</p></div><button type="button" class="pn-sheet__close" data-sheet-close aria-label="بستن فیلترها">✕</button></header><div class="pn-sheet__body">';
    foreach ($groups as $key => $group) {
        [$label, $options] = $group;
        echo '<section class="pn-sheet__group"><h3>'.h($label).'</h3><div class="pn-sheet__chips" data-sheet-group="'.h($key).'" role="group" aria-label="'.h($label).'">';
        foreach ($options as $value => $text) {
            echo '<button type="button" class="pn-sheet__chip" data-value="'.h((string)$value).'" aria-pressed="'.($value===''?'true':'false').'">'.h($text).'</button>';
        }
    echo '</div></section>';
    }
    echo '</div><footer class="pn-sheet__foot"><button type="button" class="pn-btn pn-btn--primary" data-sheet-apply>اعمال فیلترها</button><button type="button" class="pn-btn pn-btn--ghost" data-sheet-reset>پاک‌کردن فیلترها</button></footer></div></dialog>';
}
function ws_category_assign_form(array $row,array $categories,array $rules): void {
    $current=$row['category_id']===null ? '' : (string)(int)$row['category_id'];
    echo '<form class="pn-project__category" action="/workspace/category/assign" method="post" data-ws-form><input type="hidden" name="csrf" value="'.h(csrf()).'"><input type="hidden" name="project_id" value="'.(int)$row['project_id'].'"><label><span class="sr-only">دسته‌بندی</span><select name="category_id" aria-label="دسته‌بندی پروژه"'.($rules['assignable']?'':' disabled').'>';
    echo '<option value="">بدون دسته‌بندی</option>';
    foreach ($categories as $category) echo '<option value="'.(int)$category['id'].'"'.($current===(string)(int)$category['id']?' selected':'').'>'.h($category['name']).'</option>';
    echo '</select></label><button class="pn-btn pn-btn--ghost pn-project__tool"><span>ذخیره</span></button></form>';
    if (!$rules['assignable']) echo '<p class="pn-project__note">اختصاص دسته‌بندی به پروژه در پلن پرو فعال می‌شود.</p>';
}
function ws_category_card(array $category,array $rules,int $position): void {
    $projects=(int)($category['project_count'] ?? 0);
    // The plate shows the category's own first letter, so the list stays
    // scannable without inventing an icon per category.
    $initial=mb_substr(trim((string)$category['name']),0,1);
    echo '<li class="pn-category" style="--i:'.($position>8?8:$position).'"><div class="pn-category__head"><span class="pn-category__plate" aria-hidden="true">'.($initial!=='' ? h($initial) : panel_icon('folder',16)).'</span><span class="pn-category__count'.($projects===0?' is-zero':'').'" title="'.h($projects===0?'بدون پروژه':fa($projects).' پروژه').'">'.fa($projects).'</span></div><div class="pn-category__main"><h3>'.h($category['name']).'</h3>'.($category['description']!==''?'<p>'.nl2br(h((string)$category['description'])).'</p>':'').'</div>';
    echo '<div class="pn-category__actions">';
    if ($projects>0) echo '<a class="pn-btn pn-btn--ghost pn-btn--sm pn-category__open" href="/dashboard/projects?category='.(int)$category['id'].'">دیدن پروژه‌ها</a>';
    echo '<button type="button" class="pn-btn pn-btn--ghost pn-btn--sm pn-category__editbtn" data-pn-category-edit data-id="'.(int)$category['id'].'" data-revision="'.(int)$category['revision'].'" data-name="'.h((string)$category['name']).'" data-description="'.h((string)$category['description']).'" data-max="'.(int)$rules['name_chars'].'">'.panel_icon('pencil',18).'<span>ویرایش</span></button>';
    ws_form('category/delete'); echo '<input type="hidden" name="id" value="'.(int)$category['id'].'"><button class="pn-btn pn-btn--ghost pn-btn--danger pn-btn--sm pn-category__delete" data-confirm="«'.h($category['name']).'» حذف شود؟ پروژه‌های آن بدون دسته‌بندی می‌مانند و حذف نمی‌شوند.">'.panel_icon('trash',18).'<span>حذف</span></button></form>';
    echo '</div></li>';
}

// The popups the category cards open. One create dialog and one edit dialog
// serve every card on the page; the edit fields are filled from the button's
// data attributes, so no markup is printed per category.
function ws_category_dialogs(array $rules): void {
    $max=(int)$rules['name_chars'];
    echo '<dialog class="pp-modal pn-category-dialog" data-pn-category-create aria-labelledby="pn-category-create-title"><div class="pp-modal__panel">';
    echo '<header class="pp-modal__head"><div><h2 id="pn-category-create-title">افزودن دستهٔ جدید</h2></div><button type="button" class="pp-chip-btn" data-pn-category-close aria-label="بستن">'.panel_icon('close',20).'</button></header>';
    ws_form('category/create'); echo '<div class="pp-modal__body"><label class="pp-form-field"><span class="pp-field__label">نام دسته‌بندی</span><input name="name" required maxlength="'.$max.'" placeholder="مثلاً تمرین‌های پایتون" autocomplete="off"></label><label class="pp-form-field"><span class="pp-field__label">توضیحات <small>اختیاری</small></span><textarea name="description" rows="3" maxlength="2000" placeholder="این دسته چه پروژه‌هایی را نگه می‌دارد؟"></textarea></label></div>';
    echo '<footer class="pp-modal__foot"><button type="button" class="pp-btn pp-btn--ghost" data-pn-category-close>انصراف</button><button class="pp-btn pp-btn--primary">ساخت دسته‌بندی</button></footer></form>';
    echo '</div></dialog>';

    echo '<dialog class="pp-modal pn-category-dialog" data-pn-category-form aria-labelledby="pn-category-edit-title"><div class="pp-modal__panel">';
    echo '<header class="pp-modal__head"><div><h2 id="pn-category-edit-title">ویرایش دسته‌بندی</h2></div><button type="button" class="pp-chip-btn" data-pn-category-close aria-label="بستن">'.panel_icon('close',20).'</button></header>';
    ws_form('category/update'); echo '<div class="pp-modal__body"><input type="hidden" name="id" value="" data-pn-category-id><input type="hidden" name="revision" value="" data-pn-category-revision><label class="pp-form-field"><span class="pp-field__label">نام دسته‌بندی</span><input name="name" required maxlength="'.$max.'" value="" autocomplete="off" data-pn-category-name></label><label class="pp-form-field"><span class="pp-field__label">توضیحات <small>اختیاری</small></span><textarea name="description" rows="3" maxlength="2000" data-pn-category-description></textarea></label></div>';
    echo '<footer class="pp-modal__foot"><button type="button" class="pp-btn pp-btn--ghost" data-pn-category-close>انصراف</button><button class="pp-btn pp-btn--primary">ذخیرهٔ تغییرات</button></footer></form>';
    echo '</div></dialog>';
}

// How many category cards the index shows before the rest move to their own
// page. Four fill one row on a laptop and read as a summary, not a list.
const WS_CATEGORY_PREVIEW = 4;

function ws_categories_panel(array $u,array $rules): void {
    $categories=project_category_list((int)$u['id']);
    $count=count($categories); $limit=$rules['limit'];
    echo '<section class="pn-projects__section pn-categories"><div class="pn-projects__head"><span class="pn-projects__head-icon" aria-hidden="true">'.panel_icon('folder',18).'</span><h2>دسته‌بندی و برچسب پروژه‌ها</h2><span class="pn-projects__count">'.fa($count).($limit!==null&&$rules['paid']?' از '.fa($limit):'').' دسته</span></div>';
    if (!$rules['paid']) {
        // Free sees the feature, not a broken control: the existing categories
        // stay readable, and the locked panel says what Pro adds.
        echo '<p class="pn-categories__lead">دسته‌بندی و برچسب‌گذاری، پروژه‌ها را در فهرست میزکارها قابل فیلتر می‌کند. این بخش در پلن پرو فعال است.</p>';
        if ($categories) {
            echo '<ul class="pn-categories__list is-readonly">';
            foreach ($categories as $category) {
                $projects=(int)($category['project_count'] ?? 0);
                echo '<li class="pn-category"><div class="pn-category__main"><h3>'.h($category['name']).'</h3></div><div class="pn-category__actions"><span class="pn-category__count'.($projects===0?' is-zero':'').'" title="'.h($projects===0?'بدون پروژه':fa($projects).' پروژه').'">'.fa($projects).'</span></div></li>';
            }
            echo '</ul>';
        }
        echo '<div class="pn-categories__lock" data-pn-lock><span class="pn-lock__mark" aria-hidden="true">'.panel_icon('lock',22).'</span><div class="pn-lock__copy"><span class="pn-lock__plan">'.panel_icon('chain',13).' ویژهٔ پلن پرو</span><h3>دسته‌بندی و برچسب‌گذاری در پلن پرو</h3><p>با پلن پرو پروژه‌ها را دسته‌بندی کن و برچسب بزن تا با فیلتر دسته و برچسب، میزکارهایت را سریع پیدا کنی. یادداشت‌ها، کارها و مدیریت فایل در پلن رایگان بدون محدودیت است.</p></div>';
        echo '<a class="pn-btn pn-btn--primary pn-lock__cta" href="'.h(url('courses#plans')).'" data-pn-upgrade><span data-pn-upgrade-label>ارتقا به پلن پرو</span></a></div>';
        echo '</section>';
        return;
    }
    if ($categories) {
        echo '<ul class="pn-categories__list">';
        foreach (array_slice($categories,0,WS_CATEGORY_PREVIEW) as $position=>$category) ws_category_card($category,$rules,(int)$position);
        echo '</ul>';
    } else {
        echo '<p class="pn-categories__empty">هنوز دسته‌بندی نساخته‌ای. اولین دسته را با یک نام بساز؛ مثلاً «تمرین‌های پایتون» یا «پروژه‌های آزاد».</p>';
    }
    echo '<div class="pn-categories__foot">';
    echo '<button type="button" class="pn-btn pn-btn--primary pn-categories__create" data-pn-category-new>'.panel_icon('plus',20).'<span>افزودن دستهٔ جدید</span></button>';
    if ($count>WS_CATEGORY_PREVIEW) echo '<a class="pn-btn pn-btn--ghost pn-categories__all" href="'.h(url('dashboard/categories')).'">'.panel_icon('folder',18).'<span>همهٔ دسته‌ها</span><span class="pn-categories__allcount">'.fa($count).'</span></a>';
    echo '</div>';
    if ($limit!==null && $count>=$limit) echo '<p class="pn-categories__note">سقف دسته‌بندی‌های حساب پر شده است؛ برای ساخت دستهٔ تازه یکی را حذف کن.</p>';
    ws_category_dialogs($rules);
    echo '</section>';
}

// Every category on its own page, with the same cards and the same popups. The
// index shows a four-card summary; this page is where the rest live.
function ws_categories_page(array $u): void {
    ws_assets();
    $rules=project_category_plan_rules($u);
    $categories=project_category_list((int)$u['id']);
    $count=count($categories); $limit=$rules['limit'];
    echo '<main class="panel-content"><section class="pn-projects ws-categories-page">';
    echo '<header class="pn-projects__hero"><div class="pn-projects__intro"><span class="pn-eyebrow">'.panel_icon('folder',14).' سازمان پروژه‌ها</span><h1>همهٔ دسته‌ها</h1><p>هر دسته، گروهی از پروژه‌های شخصی تو است. حذف یک دسته‌بندی، پروژه‌های آن را حذف نمی‌کند؛ فقط بی‌دسته می‌شوند.</p></div><dl class="pn-projects__kpis"><div class="pn-projects__kpi"><span class="pn-projects__kpi-icon" aria-hidden="true">'.panel_icon('folder',18).'</span><dt>دسته‌ها</dt><dd>'.fa($count).($limit!==null?' از '.fa($limit):'').'</dd></div></dl></header>';
    echo '<a class="pp-back" href="'.h(url('dashboard/projects')).'">'.panel_icon('chevron',18).' بازگشت به پروژه‌ها</a>';
    echo '<section class="pn-projects__section pn-categories">';
    if (!$rules['paid']) {
        echo '<p class="pn-categories__lead">دسته‌بندی و برچسب‌گذاری در پلن پرو فعال است.</p>';
        if ($categories) {
            echo '<ul class="pn-categories__list is-readonly">';
            foreach ($categories as $position=>$category) {
                $projects=(int)($category['project_count'] ?? 0);
                echo '<li class="pn-category"><div class="pn-category__main"><h3>'.h($category['name']).'</h3>'.($category['description']!==''?'<p>'.nl2br(h((string)$category['description'])).'</p>':'').'</div><div class="pn-category__actions"><span class="pn-category__count'.($projects===0?' is-zero':'').'" title="'.h($projects===0?'بدون پروژه':fa($projects).' پروژه').'">'.fa($projects).'</span></div></li>';
            }
            echo '</ul>';
        }
    } elseif ($categories) {
        echo '<ul class="pn-categories__list">';
        foreach ($categories as $position=>$category) ws_category_card($category,$rules,(int)$position);
        echo '</ul>';
    } else {
        echo '<p class="pn-categories__empty">هنوز دسته‌بندی نساخته‌ای. اولین دسته را با یک نام بساز؛ مثلاً «تمرین‌های پایتون» یا «پروژه‌های آزاد».</p>';
    }
    if ($rules['paid']) {
        echo '<div class="pn-categories__foot"><button type="button" class="pn-btn pn-btn--primary pn-categories__create" data-pn-category-new>'.panel_icon('plus',20).'<span>افزودن دستهٔ جدید</span></button></div>';
        if ($limit!==null && $count>=$limit) echo '<p class="pn-categories__note">سقف دسته‌بندی‌های حساب پر شده است؛ برای ساخت دستهٔ تازه یکی را حذف کن.</p>';
        ws_category_dialogs($rules);
    }
    echo '</section></section></main>';
}
function ws_index(array $u): void {
    ws_assets();
    $userId=(int)$u['id']; $pdo=db();
    $rules=project_category_plan_rules($u);
    $categories=project_category_list($userId);
    $categoryNames=[]; foreach ($categories as $category) $categoryNames[(int)$category['id']]=$category['name'];
    $workspaces=$pdo->prepare('SELECT p.catalog_index,p.category_id,w.project_id,w.title,w.bytes,w.revision,w.deleted_at,w.updated_at FROM project_workspaces w JOIN projects p ON p.id=w.project_id WHERE p.user_id=? ORDER BY w.updated_at DESC');
    $workspaces->execute([$userId]); $wsRows=$workspaces->fetchAll();
    $byIndex=[]; $live=0; $trash=0;
    foreach ($wsRows as $row) {
        if ($row['deleted_at']===null) $live++; else $trash++;
        if ((int)$row['catalog_index']>=100) $byIndex[(int)$row['catalog_index']-100]=$row;
    }
    $doneKeys=array_column(q('SELECT learning_key,xp,completed_at FROM project_completions WHERE user_id=? ORDER BY completed_at DESC,learning_key',[$userId])->fetchAll(),'learning_key');
    $doneSet=array_flip($doneKeys);
    $totalXp=0; foreach (q('SELECT xp FROM project_completions WHERE user_id=?',[$userId])->fetchAll() as $row) $totalXp+=(int)$row['xp'];
    $templates=[];
    foreach (q("SELECT id,title,instructions,course_id,lesson_id,status FROM workspace_templates WHERE status='published' ORDER BY id DESC LIMIT 100")->fetchAll() as $template) {
        if (ws_template_allowed($template,$userId)) $templates[]=$template;
    }
    $legacy=[];
    foreach (q('SELECT p.id,p.catalog_index FROM projects p LEFT JOIN project_workspaces w ON w.project_id=p.id WHERE p.user_id=? AND w.project_id IS NULL AND p.catalog_index>=0 ORDER BY p.created_at DESC',[$userId])->fetchAll() as $project) {
        if (isset(LEGACY_PROJECTS[$project['catalog_index']])) $legacy[]=$project;
    }
    $started=count($byIndex);
    $completedInStarted=0; foreach (array_keys($byIndex) as $index) if (isset($doneSet[PROJECTS[$index]['key'] ?? ''])) $completedInStarted++;
    echo '<section class="pn-projects ws-index" data-pn-projects>';
    // The hero: the page's own copy, the four real figures, and one row of quick
    // actions under both. Nothing decorative sits where the numbers go, so the
    // first screen is information.
    echo '<header class="pn-projects__hero"><div class="pn-projects__intro"><span class="pn-eyebrow">میزکار پایتون</span><h1>پروژه‌های من</h1><p>هر چیزی که در فضای یادگیری ساختی، همان‌جاست: فایل‌ها، اجراها و امتیاز واقعی. یک پروژه انتخاب کن یا از صفر شروع کن.</p></div><dl class="pn-projects__kpis">';
    foreach ([
        ['folder', 'پروژه‌های فعال', $live],
        ['badge', 'تمرین‌های تأییدشده', count($doneKeys)],
        ['spark', 'امتیاز تجربه', $totalXp],
        ['trash', 'سطل بازیافت', $trash],
    ] as [$icon, $label, $value]) {
        echo '<div class="pn-projects__kpi"><span class="pn-projects__kpi-icon" aria-hidden="true">'.panel_icon($icon,18).'</span><dt>'.h($label).'</dt><dd data-count="'.(int)$value.'">'.fa((int)$value).'</dd></div>';
    }
    // The three quick actions keep their own row: the new-project field, the
    // create button and the catalogue link, all on one baseline.
    echo '</dl><div class="pn-projects__quick">';
    ws_form('create'); echo '<label class="sr-only" for="pn-new-project">نام پروژهٔ جدید</label><input id="pn-new-project" name="title" required maxlength="180" value="پروژه پایتون" placeholder="نام پروژه"><button class="pn-btn pn-btn--primary">ساخت پروژهٔ خالی</button></form>';
    linkto('projects','دیدن کاتالوگ پروژه‌ها','pn-btn pn-btn--ghost');
    echo '</div></header>';
    echo '<p role="status" aria-live="polite" data-ws-message></p>';
    ws_limit_dialog();
    ws_categories_panel($u,$rules);

    $categoryFilter=$_GET['category'] ?? '';
    $categoryFilter=is_string($categoryFilter) ? $categoryFilter : '';
    $categoryIds=array_map('intval',array_column($categories,'id'));
    if ($categoryFilter!=='uncategorized' && !(ctype_digit($categoryFilter) && in_array((int)$categoryFilter,$categoryIds,true))) $categoryFilter='';
    // Tags are only read when the tables exist; an account that has never used
    // them sees no tag row at all rather than an empty one.
    $tagsAvailable=pp_tables_ready();
    $tagMap=$tagsAvailable ? pp_tag_map($userId) : [];
    $tagList=$tagsAvailable ? pp_tag_list($userId) : [];
    $tagFilter=$_GET['tag'] ?? '';
    $tagFilter=is_string($tagFilter) ? $tagFilter : '';
    $tagIds=array_map(static fn(array $t): int=>(int)$t['id'],$tagList);
    if (!(ctype_digit($tagFilter) && in_array((int)$tagFilter,$tagIds,true))) $tagFilter='';
    echo '<div class="pn-projects__section" data-category-section>';

    // The workspace list opens with a masthead and one command bar: search,
    // status, order and reset. Everything here is applied on the client to the
    // rows the server already sent, so a filter never costs a round trip.
    echo '<div class="pn-canvas-head"><div class="pn-canvas-head__copy"><span class="pn-eyebrow">'.panel_icon('window',14).' میزکارهای فعال</span><h2>پروژه‌هایی که در جریان داری</h2></div><span class="pn-canvas-head__count" data-project-count>'.fa($live).' میزکار</span></div>';
    echo '<div class="pn-command" role="group" aria-label="جست‌وجو، فیلتر و ترتیب میزکارها"><label class="pn-command__search"><span class="sr-only">جست‌وجوی میزکار</span><span class="pn-command__search-icon" aria-hidden="true">'.panel_icon('search',18).'</span><input type="search" id="pn-project-search" placeholder="جست‌وجوی نام، موضوع یا دسته…" autocomplete="off" maxlength="80" data-project-search></label>';
    echo '<label class="pn-command__field"><span>وضعیت</span><select data-project-filter="state"><option value="">همه</option><option value="active">در جریان</option><option value="done">تأییدشده</option></select></label>';
    echo '<label class="pn-command__field"><span>ترتیب</span><select data-project-sort><option value="recent">تازه‌ترین</option><option value="oldest">قدیمی‌ترین</option><option value="name">نام (الفبا)</option><option value="state">وضعیت</option></select></label>';
    echo '<button type="button" class="pn-filter-reset" data-project-reset hidden>پاک‌کردن فیلترها</button>';
    echo '<button type="button" class="pn-command__sheet" data-open-sheet="project-sheet" aria-haspopup="dialog" aria-controls="project-sheet">فیلترها</button></div>';

    $activeRows=array_values(array_filter($wsRows,fn(array $row): bool=>$row['deleted_at']===null));
    // Each scope link keeps the other filter, so browsing a tag never silently
    // drops the category the learner was already inside.
    $scopeUrl=static function(string $category,string $tag): string {
        $query=array_filter(['category'=>$category,'tag'=>$tag],static fn(string $v): bool=>$v!=='');
        return '/dashboard/projects'.($query?'?'.http_build_query($query):'');
    };
    if ($categories) {
        echo '<nav class="pn-projects__scope" aria-label="فیلتر بر اساس دسته‌بندی"><a href="'.h($scopeUrl('',$tagFilter)).'"'.($categoryFilter===''?' aria-current="page"':'').'>همه <span>'.fa($live).'</span></a>';
        foreach ($categories as $category) {
            $count=(int)$category['project_count'];
            echo '<a href="'.h($scopeUrl((string)(int)$category['id'],$tagFilter)).'"'.($categoryFilter===(string)$category['id']?' aria-current="page"':'').'>'.h($category['name']).' <span>'.fa($count).'</span></a>';
        }
        $uncategorized=count(array_filter($activeRows,fn(array $row): bool=>$row['category_id']===null));
        if ($uncategorized>0 || $categoryFilter==='uncategorized') echo '<a href="'.h($scopeUrl('uncategorized',$tagFilter)).'"'.($categoryFilter==='uncategorized'?' aria-current="page"':'').'>بدون دسته‌بندی <span>'.fa($uncategorized).'</span></a>';
        echo '</nav>';
    }
    if ($categoryFilter!=='') {
        $activeRows=array_values(array_filter($activeRows,$categoryFilter==='uncategorized'
            ? fn(array $row): bool=>$row['category_id']===null
            : fn(array $row): bool=>(int)$row['category_id']===(int)$categoryFilter));
    }
    if ($tagList) {
        echo '<nav class="pn-projects__scope pn-projects__scope--tags" aria-label="فیلتر بر اساس برچسب"><span class="pn-projects__scope-label">'.panel_icon('tag',14).' برچسب</span>';
        foreach ($tagList as $tag) {
            $count=(int)$tag['project_count'];
            if ($count===0 && (string)$tag['id']!==$tagFilter) continue;
            echo '<a href="'.h($scopeUrl($categoryFilter,(string)(int)$tag['id'])).'"'.($tagFilter===(string)$tag['id']?' aria-current="page"':'').'>'.h($tag['name']).' <span>'.fa($count).'</span></a>';
        }
        echo '</nav>';
    }
    $tagFiltered=$tagFilter!=='';
    if ($tagFiltered) {
        $activeRows=array_values(array_filter($activeRows,fn(array $row): bool=>isset($tagMap[(int)$row['project_id']]) && in_array((int)$tagFilter,array_column($tagMap[(int)$row['project_id']],'id'),true)));
    }
    if (!$activeRows && ($categoryFilter!=='' || $tagFiltered)) {
        // Filtered empty: the account may still hold projects elsewhere, so this
        // must not read like the "you have no projects yet" onboarding state.
        $filterName='';
        if ($tagFiltered) foreach ($tagList as $tag) if ((string)$tag['id']===$tagFilter) $filterName=(string)$tag['name'];
        $emptyTitle=$tagFiltered
            ? ($filterName!==''?'پروژه‌ای با برچسب «'.$filterName.'» نیست':'با این برچسب پروژهٔ فعالی نیست')
            : ($categoryFilter==='uncategorized'?'همهٔ پروژه‌های فعال دسته‌بندی شده‌اند':'در این دسته‌بندی پروژهٔ فعالی نیست');
        echo '<div class="pn-projects__empty is-filtered"><strong>'.h($emptyTitle).'</strong><p>'.($tagFiltered?'برچسب را از صفحهٔ سازمان پروژه تغییر بده یا فیلتر را بردار.':'از هر کارت پروژه، دستهٔ آن را از فهرست انتخاب کن یا یک پروژهٔ تازه بساز.').'</p><a class="pn-btn pn-btn--ghost" href="/dashboard/projects">دیدن همهٔ پروژه‌ها</a></div>';
    } elseif (!$activeRows) {
        echo '<div class="pn-projects__empty"><strong>هنوز میزکاری نداری</strong><p>یک چالش را از کاتالوگ انتخاب کن یا پروژهٔ خالی بساز؛ فایل‌ها و تاریخچهٔ اجرا در حساب خودت ذخیره می‌شوند.</p>';
        linkto('dashboard/challenges','انتخاب از چالش‌ها','pn-btn pn-btn--primary'); echo '</div>';
    } else {
        echo '<div class="pn-projects__grid" data-project-grid>';
        $cardIndex=0;
        foreach ($activeRows as $row) {
            $index=(int)$row['catalog_index']-100; $def=$index>=0 ? (PROJECTS[$index] ?? null) : null;
            $done=$def && isset($doneSet[$def['key']]);
            $currentCategory=$row['category_id']===null ? null : (int)$row['category_id'];
            $rowTags=$tagMap[(int)$row['project_id']] ?? [];
            $tagNames=implode(' ',array_column($rowTags,'name'));
            $searchText=implode(' ', array_filter([(string)$row['title'],$def['topic'] ?? 'میزکار آزاد',$currentCategory!==null && isset($categoryNames[$currentCategory]) ? $categoryNames[$currentCategory] : '',$def['goal'] ?? '',$tagNames]));
            // --i staggers the entrance; the number is the project's own place
            // in the catalogue, not a made-up sequence.
            echo '<article class="pn-project' . ($done ? ' is-done' : '') . '" id="project-'.(int)$row['project_id'].'" data-project data-state="'.($done?'done':'active').'" data-name="'.h((string)$row['title']).'" data-updated="'.(int)strtotime((string)$row['updated_at']).'" data-search="'.h($searchText).'" style="--i:'.($cardIndex>12?12:$cardIndex).'"><div class="pn-project__top"><span class="pn-project__topic">'.h(ws_topic_label($def['topic'] ?? 'میزکار آزاد')).($currentCategory!==null && isset($categoryNames[$currentCategory]) ? ' · '.h($categoryNames[$currentCategory]) : '').'</span>'.($def?'<span class="pn-project__index" aria-label="'.h('شمارهٔ پروژه در کاتالوگ: '.fa($index+1)).'">'.fa($index+1).'</span>':'').'<span class="pn-status '.($done?'pn-status--done':'pn-status--run').'">'.($done?'تأییدشده':'در جریان').'</span></div><h3>'.h($row['title']).'</h3>';
            if ($rowTags) {
                echo '<ul class="pn-project__tags" aria-label="برچسب‌های پروژه">';
                foreach ($rowTags as $tag) { echo '<li>'; pp_tag_chip($tag,'pn-project__tag'); echo '</li>'; }
                echo '</ul>';
            }
            echo '<dl class="pn-project__meta"><div><dt>فایل</dt><dd>'.fa($row['bytes']).' بایت</dd></div><div><dt>نسخه</dt><dd>'.fa($row['revision']).'</dd></div><div><dt>آخرین تغییر</dt><dd>'.h(jdate((string)$row['updated_at'])).'</dd></div></dl><div class="pn-project__foot">';
            linkto('dashboard/workspace/'.(int)$row['project_id'],'بازکردن میزکار','pn-btn pn-btn--primary');
            if ($def) linkto('project/'.(int)$index,'راهنمای پروژه','pn-btn pn-btn--ghost');
            echo '</div>';
            // Secondary settings live in one region under the actions: the way
            // into the organisation screen, the category, then two peer buttons.
            echo '<div class="pn-project__tools">';
            echo '<a class="pn-project__organize" href="'.h(url('dashboard/projects/'.(int)$row['project_id'])).'">'.panel_icon('note',18).'<span>سازمان، یادداشت و کارها</span></a>';
            if ($categories) ws_category_assign_form($row,$categories,$rules);
            echo '<div class="pn-project__toolrow">';
            if ($categories) ws_category_remove_form($row,$rules['assignable'] && $row['category_id']!==null);
            ws_rename_form($row);
            echo '</div></div></article>';
            $cardIndex++;
        }
        echo '</div>';
        // Only the client-side filters can produce this state, so it ships hidden
        // and the script reveals it when nothing matches.
        echo '<div class="pn-empty" data-project-empty hidden><span class="pn-empty__icon">'.panel_icon('search',24).'</span><h3>میزکاری با این فیلتر پیدا نشد</h3><p>جست‌وجو را کوتاه‌تر کن یا وضعیت را روی «همه» بگذار؛ میزکارهایت حذف نشده‌اند.</p><button type="button" class="pn-btn pn-btn--ghost" data-project-reset>پاک‌کردن فیلترها</button></div>';
    }
    echo '</div>';

    // The recycle bin is always on the page, so an empty one says so instead of
    // vanishing. Restore comes first and permanent deletion second; both are the
    // same lifecycle endpoints, with the same revision guard and confirmation.
    echo '<details class="pn-projects__trash'.($trash===0?' is-empty':'').'"><summary><span class="pn-trash__icon" aria-hidden="true">'.panel_icon('trash',18).'</span><span class="pn-trash__title">سطل بازیافت</span><span class="pn-trash__count'.($trash===0?' is-zero':'').'">'.fa($trash).' پروژه</span></summary><div class="pn-trash__body">';
    if ($trash===0) {
        echo '<p class="pn-trash__empty">سطل بازیافت خالی است. پروژه‌ای که به سطل ببری تا زمان بازیابی همین‌جا می‌ماند و سهمیهٔ پروژه‌های فعال را اشغال نمی‌کند.</p>';
    } else {
        echo '<p class="pn-trash__note">پروژه‌های حذف‌شده تا بازیابی، سهمیهٔ پروژه‌های فعال شما را اشغال نمی‌کنند. حذف دائمی، فایل‌ها، نسخه‌ها و تاریخچهٔ اجرای پروژه را پاک می‌کند و بازگشتی ندارد.</p><div class="pn-projects__grid">';
        foreach ($wsRows as $row) {
            if ($row['deleted_at']===null) continue;
            echo '<article class="pn-project is-trashed"><div class="pn-project__top"><span class="pn-project__topic">در سطل بازیافت</span><span class="pn-status pn-status--idle">حذف‌شده</span></div><h3>'.h($row['title']).'</h3><p class="pn-project__desc">حذف‌شده در '.h(jdate((string)$row['deleted_at'])).' — تا بازیابی، سهمیهٔ پروژه‌های فعال را اشغال نمی‌کند.</p><dl class="pn-project__meta"><div><dt>فایل</dt><dd>'.fa($row['bytes']).' بایت</dd></div><div><dt>نسخه</dt><dd>'.fa($row['revision']).'</dd></div></dl><div class="pn-project__foot">';
            ws_form('restore'); echo '<input type="hidden" name="id" value="'.(int)$row['project_id'].'"><input type="hidden" name="revision" value="'.(int)$row['revision'].'"><button class="pn-btn pn-btn--ghost">بازیابی پروژه</button></form>';
            ws_lifecycle_form('workspace/purge',['id'=>(int)$row['project_id'],'revision'=>(int)$row['revision'],'confirm'=>'delete'],'','حذف دائمی','pn-btn pn-btn--ghost pn-btn--danger','«'.$row['title'].'» برای همیشه حذف شود؟ فایل‌ها، نسخه‌ها و تاریخچهٔ اجرای این پروژه پاک می‌شوند و بازگشتی نیست. اگر چالش آن تأیید شده باشد، امتیازش هم برداشته می‌شود.');
            echo '</div></article>';
        }
        echo '</div>';
    }
    echo '</div></details>';

    // The educational catalogue: browse, filter and save into the personal list.
    echo '<script src="/assets/library.js?v=7" defer></script>';
    ws_library($u);

    echo '<div class="pn-projects__section"><div class="pn-projects__head"><span class="pn-projects__head-icon" aria-hidden="true">'.panel_icon('badge',18).'</span><h2>تمرین‌های منتشرشده</h2><span class="pn-projects__count">'.fa(count($templates)).' تمرین در دسترس</span></div>';
    if (!$templates) {
        echo '<div class="pn-projects__empty"><strong>فعلاً تمرین منتشرشده‌ای نیست</strong><p>تمرین‌های کدنویسی دوره‌ها به‌محض انتشار، همین‌جا و در همین میزکار ظاهر می‌شوند.</p></div>';
    } else {
        echo '<div class="pn-projects__grid pn-projects__grid--templates">';
        $templateIndex=0;
        foreach ($templates as $template) {
            echo '<article class="pn-project pn-exercise" style="--i:'.($templateIndex>12?12:$templateIndex).'"><span class="pn-exercise__spine" aria-hidden="true"></span><div class="pn-project__top"><span class="pn-project__topic">تمرین دوره</span><span class="pn-exercise__glyph" aria-hidden="true">'.panel_icon('terminal',18).'</span></div><h3>'.h($template['title']).'</h3><p class="pn-project__desc">'.h((string)$template['instructions']).'</p><div class="pn-project__foot">';
            ws_form('create'); echo '<input type="hidden" name="template_id" value="'.(int)$template['id'].'"><button class="pn-btn pn-btn--primary">شروع یا ادامه</button></form></div></article>';
            $templateIndex++;
        }
        echo '</div>';
    }
    echo '</div>';

    if ($legacy) {
        echo '<div class="pn-projects__section"><div class="pn-projects__head"><h2>پروژه‌های قبلی</h2><span>'.fa(count($legacy)).' مورد</span></div><div class="pn-projects__grid">';
        foreach ($legacy as $project) {
            echo '<article class="pn-project"><h3>'.h(LEGACY_PROJECTS[$project['catalog_index']]['title']).'</h3><p class="pn-project__desc">فایل main.py خالی از منطق پروژه ساخته می‌شود؛ دادهٔ ساختگی اضافه نمی‌شود.</p><div class="pn-project__foot">';
            ws_form('legacy'); echo '<input type="hidden" name="id" value="'.(int)$project['id'].'"><button class="pn-btn pn-btn--ghost">بازکردن میزکار</button></form></div></article>';
        }
        echo '</div></div>';
    }

    // The catalogue picker is gone: the library and the challenges page already
    // hold every project, and a second list on this page only repeated them.
    ws_filter_sheet('project-sheet','فیلتر میزکارها','وضعیت میزکار را انتخاب کن و «اعمال فیلترها» را بزن؛ همان فهرست دسکتاپ به‌روز می‌شود.',[
        'state'=>['وضعیت',[''=> 'همه','active'=>'در جریان','done'=>'تأییدشده']],
    ]);
    ws_rename_dialog();
    echo '</section>';
}

function ws_challenge_card(array $p,int $index,?array $workspace,bool $done): void {
    $level=(string)$p['level'];
    $state=$done ? 'done' : ($workspace && $workspace['deleted_at']===null ? 'active' : ($workspace ? 'restore' : 'new'));
    $labels=['done'=>['pn-status--done','تأییدشده'],'active'=>['pn-status--run','در جریان'],'restore'=>['pn-status--idle','در سطل بازیافت'],'new'=>['pn-status--idle','شروع‌نشده']];
    // The searchable text is rendered with the card, so filtering never has to
    // read the DOM: title, goal, description, topic and level are one string.
    $search=implode(' ', [$p['title'],$p['goal'],$p['description'],$p['topic'],$level]);
    echo '<article class="pn-challenge is-'.$state.'" id="challenge-'.$index.'" data-challenge data-topic="'.h($p['topic']).'" data-level="'.h($level).'" data-state="'.$state.'" data-name="'.h($p['title']).'" data-minutes="'.(int)$p['minutes'].'" data-xp="'.(int)$p['xp'].'" data-search="'.h($search).'">';
    echo '<div class="pn-challenge__top"><span class="pn-challenge__index" aria-hidden="true">'.fa($index+1).'</span><span class="pn-challenge__topic">'.h(ws_topic_label($p['topic'])).'</span><span class="pn-challenge__level">'.h($level).'</span><span class="pn-status '.$labels[$state][0].'">'.$labels[$state][1].'</span></div>';
    echo '<h3 class="pn-challenge__title"><a href="/project/'.$index.'">'.h($p['title']).'</a></h3>';
    echo '<p class="pn-challenge__desc">'.h($p['description']).'</p>';
    echo '<p class="pn-challenge__goal"><span>هدف</span>'.h($p['goal']).'</p>';
    echo '<dl class="pn-challenge__meta"><div><dt>زمان</dt><dd>'.fa((int)$p['minutes']).' دقیقه</dd></div><div><dt>جایزه</dt><dd>'.fa((int)$p['xp']).' XP</dd></div></dl>';
    echo '<div class="pn-challenge__foot">';
    if ($state==='restore') {
        ws_form('restore'); echo '<input type="hidden" name="id" value="'.(int)$workspace['project_id'].'"><input type="hidden" name="revision" value="'.(int)$workspace['revision'].'"><button class="pn-btn pn-btn--ghost">بازیابی پروژه</button></form>';
    } elseif ($state==='active') linkto('dashboard/workspace/'.(int)$workspace['project_id'],'ادامه در میزکار','pn-btn pn-btn--primary');
    elseif ($state==='done') {
        linkto('project/'.$index,'مرور و بازبینی','pn-btn pn-btn--ghost');
    } else { ws_form('create'); echo '<input type="hidden" name="challenge_index" value="'.$index.'"><button class="pn-btn pn-btn--primary">شروع چالش</button></form>'; }
    echo '<a class="pn-challenge__guide" href="/project/'.$index.'">راهنما</a></div></article>';
}
function ws_challenges(array $u): void {
    ws_assets();
    $userId=(int)$u['id'];
    $weekly=lp_weekly_challenge();
    $workspaces=[];
    foreach (q('SELECT p.catalog_index,w.project_id,w.deleted_at,w.revision FROM projects p JOIN project_workspaces w ON w.project_id=p.id WHERE p.user_id=? AND p.catalog_index>=100',[$userId])->fetchAll() as $row) $workspaces[(int)$row['catalog_index']-100]=$row;
    $completed=q('SELECT learning_key,xp FROM project_completions WHERE user_id=?',[$userId])->fetchAll();
    $doneKeys=array_column($completed,'learning_key');
    $doneSet=array_flip($doneKeys);
    $doneCount=count($doneSet);
    $total=count(PROJECTS);
    $totalXp=0; foreach ($completed as $row) $totalXp+=(int)$row['xp'];
    $activeCount=0; foreach ($workspaces as $row) if ($row['deleted_at']===null) $activeCount++;
    $weeklyIndex=(int)$weekly['index'];
    $weeklyDone=isset($doneSet[PROJECTS[$weeklyIndex]['key'] ?? '']);
    $weeklyWs=$workspaces[$weeklyIndex] ?? null;
    $topics=[]; $levels=[];
    foreach (PROJECTS as $p) { $topics[$p['topic']]=($topics[$p['topic']] ?? 0)+1; $levels[$p['level']]=($levels[$p['level']] ?? 0)+1; }

    echo '<section class="pn-challenges ws-challenges">';
    echo '<header class="pn-challenges__hero"><div class="pn-challenges__intro"><div class="pn-challenges__title"><span class="pn-eyebrow">تمرین، اجرا، پیشرفت</span><h1>چالش‌های پایتون و داده</h1><p>'.$total.' مسئلهٔ واقعی با هدف، معیار موفقیت و دیتاست مشخص. داخل میزکار بنویس، ارزیابی کن و XP واقعی بگیر — هر مسئله فقط یک‌بار امتیاز دارد.</p></div><dl class="pn-challenges__kpis"><div><dt>تأییدشده</dt><dd>'.fa($doneCount).' <small>از '.fa($total).'</small></dd></div><div><dt>در جریان</dt><dd>'.fa($activeCount).'</dd></div><div><dt>XP چالش‌ها</dt><dd>'.fa($totalXp).'</dd></div><div><dt>پیشرفت</dt><dd>'.fa($total>0?(int)round($doneCount/$total*100):0).'٪</dd></div></dl></div>';
    // The filter row is a sibling of the intro, so it keeps the hero's full
    // width instead of being squeezed into the copy column.
    echo '<div class="pn-challenge-filters" role="group" aria-label="جست‌وجو، فیلتر و ترتیب چالش‌ها"><label class="pn-command__search"><span class="sr-only">جست‌وجوی چالش</span><span class="pn-command__search-icon" aria-hidden="true">'.panel_icon('search',18).'</span><input type="search" id="pn-challenge-search" placeholder="جست‌وجوی عنوان، هدف یا موضوع…" autocomplete="off" maxlength="80" data-challenge-search></label>';
    echo '<label class="pn-command__field"><span>موضوع</span><select data-challenge-filter="topic"><option value="">همه</option>';
    foreach (array_keys($topics) as $topic) echo '<option value="'.h($topic).'">'.h(ws_topic_label($topic)).'</option>';
    echo '</select></label><label class="pn-command__field"><span>سطح</span><select data-challenge-filter="level"><option value="">همه</option>';
    foreach (array_keys($levels) as $level) echo '<option value="'.h($level).'">'.h($level).'</option>';
    echo '</select></label><label class="pn-command__field"><span>وضعیت</span><select data-challenge-filter="state"><option value="">همه</option><option value="new">شروع‌نشده</option><option value="active">در جریان</option><option value="done">تأییدشده</option></select></label>';
    echo '<label class="pn-command__field"><span>ترتیب</span><select data-challenge-sort><option value="catalog">کاتالوگ</option><option value="time">کم‌زمان‌ترین</option><option value="xp">بیشترین جایزه</option><option value="name">نام (الفبا)</option></select></label>';
    echo '<button type="button" class="pn-filter-reset" data-challenge-reset hidden>پاک‌کردن فیلترها</button>';
    echo '<button type="button" class="pn-command__sheet" data-open-sheet="challenge-sheet" aria-haspopup="dialog" aria-controls="challenge-sheet">فیلترها</button></div></header>';
    echo '<p role="status" aria-live="polite" data-ws-message></p>';
    ws_limit_dialog();

    $p=PROJECTS[$weeklyIndex];
    echo '<article class="pn-weekly" id="weekly-challenge"><div class="pn-weekly__copy"><span class="pn-weekly__label">چالش هفتگی</span><h2>'.h($p['title']).'</h2><p>'.h($p['goal']).'</p><p class="pn-weekly__dates">از '.h(jdate($weekly['start'])).' تا '.h(jdate(gmdate('Y-m-d H:i:s',strtotime($weekly['end'].' UTC')-1))).' · تعویض دوشنبه، ۰۰:۰۰ UTC</p></div><div class="pn-weekly__action"><span class="pn-weekly__xp">'.fa((int)$p['xp']).' XP با ارزیابی موفق</span>';
    if ($weeklyDone) echo '<span class="pn-status pn-status--done">این هفته تأیید شد</span>';
    elseif ($weeklyWs && $weeklyWs['deleted_at']===null) linkto('dashboard/workspace/'.(int)$weeklyWs['project_id'],'ادامهٔ چالش هفته','pn-btn pn-btn--primary');
    else { ws_form('create'); echo '<input type="hidden" name="challenge_index" value="'.$weeklyIndex.'"><button class="pn-btn pn-btn--primary">شروع چالش هفته</button></form>'; }
    echo '<a class="pn-weekly__link" href="#challenge-'.$weeklyIndex.'">دیدن در فهرست</a></div></article>';

    echo '<div class="pn-projects__section"><div class="pn-canvas-head"><div class="pn-canvas-head__copy"><span class="pn-eyebrow">'.panel_icon('spark',14).' کتابخانهٔ چالش‌ها</span><h2>همهٔ چالش‌ها</h2><p>امتیاز هر مسئله فقط یک بار ثبت می‌شود؛ شروع یا اجرای عادی جایزه ندارد و پایان هفته دسترسی تمرین را نمی‌بندد.</p></div><span class="pn-canvas-head__count" data-challenge-count>'.fa($total).' چالش</span></div></div>';
    echo '<div class="pn-challenges__grid">';
    foreach (PROJECTS as $index=>$p) ws_challenge_card($p,(int)$index,$workspaces[$index] ?? null,isset($doneSet[$p['key']]));
    echo '</div><div class="pn-empty" data-challenge-empty hidden><span class="pn-empty__icon" aria-hidden="true">'.panel_icon('search',24).'</span><h3>چالشی با این فیلتر پیدا نشد</h3><p>فیلترها را پاک کن تا همهٔ '.fa($total).' چالش را ببینی.</p><button type="button" class="pn-btn pn-btn--ghost" data-challenge-reset>پاک‌کردن فیلترها</button></div>';
    $topicOptions=[''=> 'همه'];
    foreach ($topics as $topic=>$count) $topicOptions[$topic]=ws_topic_label($topic).' ('.fa($count).')';
    $levelOptions=[''=> 'همه'];
    foreach ($levels as $level=>$count) $levelOptions[$level]=$level.' ('.fa($count).')';
    ws_filter_sheet('challenge-sheet','فیلتر چالش‌ها','موضوع، سطح و وضعیت را انتخاب کن و «اعمال فیلترها» را بزن؛ نتیجه همان فهرست این صفحه است.',[
        'topic'=>['موضوع',$topicOptions],
        'level'=>['سطح دشواری',$levelOptions],
        'state'=>['وضعیت',[''=> 'همه','new'=>'شروع‌نشده','active'=>'در جریان','done'=>'تأییدشده']],
    ]);
    echo '</section>';
}
function ws_editor(array $u,int $id): void {
    $row=ws_owned((int)$u['id'],$id); $definition=lp_definition((int)$row['catalog_index']); ws_assets();
    $limits=ws_limits($u);
    // The editor's tier and capabilities come from the same catalogue the
    // server gates every request with, so the page cannot offer a Pro control
    // to a Free account or hide one from Pro.
    $editor=editor_bundle($u);
    $editorFeatures=array_flip($editor['features']);
    $editorPro=$editor['tier']===EDITOR_TIER_PROFESSIONAL;
    $proControl=static function (string $action, string $feature, string $label, string $icon) use ($editorFeatures, $editorPro): string {
        $granted=$editorPro && isset($editorFeatures[$feature]);
        $title=$granted ? $label : $label.' — این قابلیت ویژهٔ پلن پرو است';
        return '<button type="button" class="ws-tool ws-tool--icon ws-tool--pro" data-ws-action="'.$action.'" data-ws-editor-feature="'.$feature.'"'.($granted ? '' : ' disabled data-locked="1"').' title="'.h($title).'" aria-label="'.h($label).'">'.panel_icon($icon,20).'</button>';
    };
    // The overflow menu uses the same grant as the icon controls; it only draws
    // its label beside the glyph, so a reader can name an action without
    // hovering it.
    $menuControl=static function (string $action,string $feature,string $label,string $icon) use ($editorFeatures,$editorPro): string {
        $granted=$editorPro && isset($editorFeatures[$feature]);
        $title=$granted ? $label : $label.' — این قابلیت ویژهٔ پلن پرو است';
        return '<button type="button" class="ws-menu-item" role="menuitem" data-ws-action="'.$action.'" data-ws-editor-feature="'.$feature.'"'.($granted ? '' : ' disabled data-locked="1"').' title="'.h($title).'" aria-label="'.h($label).'">'.panel_icon($icon,18).'<span>'.h($label).'</span></button>';
    };
    // The formatter's availability is part of the same server answer: a server
    // without the pinned formatter shows the control disabled from the first
    // paint instead of offering a button whose every request would fail.
    $editorAttr=' data-ws-editor-tier="'.h($editor['tier']).'" data-ws-editor-features="'.h(implode(',',$editor['features'])).'" data-ws-editor-settings="'.h(json_encode($editor['settings'],JSON_THROW_ON_ERROR)).'" data-ws-editor-formatter="'.(editor_formatter_ready() ? '1' : '0').'"';
    echo '<main class="ws-shell" data-ws-project="'.$id.'" data-csrf="'.h(csrf()).'"'.$editorAttr.'>';
    // The live status line stays for assistive technology; the visible feedback
    // is the toast stack the script builds, so this node never takes space.
    echo '<p role="status" aria-live="polite" data-ws-message class="ws-message ws-message--live">در حال بارگذاری پروژه…</p>';
    echo '<p class="ws-plan-notice" data-ws-plan-notice role="status" hidden></p>';
    $name=trim(preg_replace('/\s+/u',' ',(string)$row['title']));
    // Top bar. It carries the project identity and the three live states; every
    // other control lives in the activity bar or in the editor itself.
    echo '<header class="ws-topbar"><a class="ws-brand" href="/dashboard/workspace" aria-label="Noventix Studio — بازگشت به فهرست پروژه‌ها"><span class="ws-brand__word" lang="en" dir="ltr">NOVENTIX</span><span class="ws-brand__sub" lang="en" dir="ltr">Studio</span></a>';
    echo '<div class="ws-project"><span class="ws-project__label">پروژهٔ فعال</span><a class="ws-project__name" href="/dashboard/workspace" title="'.h($name).' — بازگشت به فهرست پروژه‌ها">'.h($name).'</a></div>';
    // The bar carries the project identity and the actions. The save state,
    // the kernel state and the shortcut live together in the status row under
    // the editor, so the reader has one place to look for all three.
    echo '<div class="ws-topbar__actions"><button type="button" class="ws-icon-btn" data-ws-action="sidebar" aria-expanded="true" aria-controls="ws-sidebar" title="نمایش یا بستن نوار کناری (Ctrl+B)" aria-label="نمایش یا بستن نوار کناری"><span class="ws-icon" aria-hidden="true">'.panel_icon('sidebar',17).'</span><span class="ws-icon-btn__text">نوار کناری</span></button><button type="button" class="ws-icon-btn" data-ws-action="bottom" aria-expanded="false" aria-controls="ws-bottom" title="نمایش یا بستن پنل پایین (Ctrl+`)" aria-label="نمایش یا بستن پنل پایین"><span class="ws-icon" aria-hidden="true">'.panel_icon('panel',17).'</span><span class="ws-icon-btn__text">پنل پایین</span></button><a class="ws-icon-btn" href="/dashboard/help/workspace-overview?project='.$id.'" title="راهنمای میزکار" aria-label="راهنمای میزکار"><span class="ws-icon" aria-hidden="true">'.panel_icon('lifebuoy',17).'</span><span class="ws-icon-btn__text">راهنما</span></a><a class="ws-icon-btn" href="/dashboard/workspace" title="فهرست پروژه‌ها" aria-label="فهرست پروژه‌ها"><span class="ws-icon" aria-hidden="true">‹</span><span class="ws-icon-btn__text">پروژه‌ها</span></a></div></header>';

    // The IDE. Reading right-to-left, the activity bar sits on the far edge,
    // then the sidebar, then the editor, with the dock across the bottom — the
    // arrangement a code editor uses, mirrored for this page's direction. The
    // dock starts closed so the first paint is the editor at full height; the
    // script opens it when the reader asks for a pane or when this browser
    // remembered an explicit open.
    echo '<div class="ws-ide" data-ws-workbench data-bottom="closed">';

    echo '<nav class="ws-activity" aria-label="ابزارهای محیط توسعه">';
    $activity=[
        ['explorer','files','فایل‌ها','مرور و مدیریت فایل‌های پروژه',''],
        ['search','search','جست‌وجو','جست‌وجو در فایل‌های پایتون، نوتبوک و CSV پروژه',''],
        ['versions','version','تاریخچه','تاریخچهٔ نسخه‌ها و کامیت‌ها','versions'],
        ['problems','alert','مشکلات','خطاها و هشدارهای اجرای آخر','problems'],
        ['resources','measures','منابع','مصرف منابع و سقف پلن','resources'],
        ['terminal','terminal','ترمینال','ترمینال فرمان‌های پایتون','terminal'],
        ['datasets','database','دیتاست','کتابخانهٔ دیتاست','datasets'],
    ];
    // Icon rail. Every entry is a 22px outline with a Persian tooltip; no label
    // is ever drawn beside it, so the rail keeps one width at every breakpoint.
    foreach ($activity as [$view,$icon,$label,$title,$pane]) {
        echo '<button type="button" class="ws-activity__item" data-ws-view="'.$view.'"'.($pane!=='' ? ' data-ws-bt="'.h($pane).'"' : '').' aria-pressed="false" title="'.h($title).'" aria-label="'.h($label).'"'.($pane!=='' ? ' aria-controls="ws-pane-'.h($pane).'"' : ' aria-controls="ws-sidebar"').'><span class="ws-activity__icon" aria-hidden="true">'.panel_icon($icon,22).'</span>'.($pane==='problems' ? '<span class="ws-activity__badge" data-ws-activity-problems hidden>۰</span>' : '').'</button>';
    }
    echo '<span class="ws-activity__spacer"></span>';
    echo '<button type="button" class="ws-activity__item ws-activity__item--quiet" data-ws-action="project-settings" title="اطلاعات و تنظیمات پروژه" aria-label="اطلاعات و تنظیمات پروژه"><span class="ws-activity__icon" aria-hidden="true">'.panel_icon('gear',22).'</span></button>';
    echo '</nav>';

    echo '<aside class="ws-sidebar" id="ws-sidebar" data-ws-sidebar data-ws-panel="explorer" aria-label="نوار کناری">';
    echo '<header class="ws-sidebar__head"><h2 class="ws-sidebar__title" data-ws-side-title>فایل‌های پروژه</h2><span class="ws-count" data-ws-file-count>۰</span><button type="button" class="ws-icon-btn ws-sidebar__collapse" data-ws-action="sidebar" title="بستن نوار کناری (Ctrl+B)" aria-label="بستن نوار کناری"><span aria-hidden="true">‹</span></button></header>';

    // Explorer
    echo '<section class="ws-side-view" data-ws-side="explorer" aria-label="فایل‌های پروژه">';
    echo '<div class="ws-explorer__tools" role="toolbar" aria-label="ابزارهای فایل"><button type="button" class="ws-tool ws-tool--icon ws-explorer__find" data-ws-action="find-file" title="جست‌وجوی نام فایل" aria-label="جست‌وجوی نام فایل">'.panel_icon('search',16).'</button><button type="button" class="ws-tool ws-tool--icon" data-ws-action="new-file" aria-expanded="false" disabled title="فایل جدید" aria-label="فایل جدید">'.panel_icon('plus',16).'</button><button type="button" class="ws-tool ws-tool--icon" data-ws-action="new-folder" aria-expanded="false" disabled title="پوشهٔ جدید" aria-label="پوشهٔ جدید">'.panel_icon('folder',16).'</button><button type="button" class="ws-tool ws-tool--icon" data-ws-action="refresh-tree" disabled title="به‌روزرسانی" aria-label="به‌روزرسانی فهرست فایل‌ها">'.panel_icon('refresh',16).'</button><button type="button" class="ws-tool ws-tool--icon" data-ws-action="collapse-tree" title="بستن همهٔ پوشه‌ها" aria-label="بستن همهٔ پوشه‌ها">'.panel_icon('collapse',16).'</button><button type="button" class="ws-tool ws-tool--icon ws-explorer__more" data-ws-explorer-more aria-haspopup="menu" aria-expanded="false" title="عملیات بیشتر" aria-label="عملیات بیشتر روی فایل انتخاب‌شده">'.panel_icon('more',16).'</button></div>';
    // The filter is the file search: it reads the project's own manifest and
    // narrows the tree as the name is typed. The glyph and the clear control
    // sit inside the field so the text never runs under either of them.
    echo '<div class="ws-tree-search" data-ws-tree-search><span class="ws-tree-search__glyph" aria-hidden="true">'.panel_icon('search',15).'</span><input data-ws-tree-filter dir="rtl" maxlength="80" autocomplete="off" spellcheck="false" placeholder="جست‌وجوی نام فایل…" aria-label="جست‌وجوی نام فایل در پروژه"><button type="button" class="ws-tree-search__clear" data-ws-tree-clear hidden title="پاک‌کردن جست‌وجو" aria-label="پاک‌کردن جست‌وجو">✕</button></div>';
    echo '<form class="ws-create" data-ws-create hidden><label><span data-ws-create-label>نام فایل جدید</span><input data-ws-create-input dir="ltr" maxlength="120" autocomplete="off" spellcheck="false" placeholder="example.py"></label><p class="ws-create-hint" data-ws-create-hint></p><div class="ws-create-actions"><button type="submit" class="ws-tool" data-ws-create-submit>تأیید</button><button type="button" class="ws-tool" data-ws-create-cancel>انصراف</button></div></form>';
    echo '<div data-ws-tree class="ws-tree" role="tree" aria-label="ساختار فایل‌ها و پوشه‌ها"><p class="ws-tree-empty">در حال خواندن فایل‌ها…</p></div>';
    echo '<p class="ws-tree-hint">برای انتقال، فایل را روی پوشهٔ مقصد بکش. برای منوی عملیات، روی فایل راست‌کلیک کن یا دکمهٔ ⋯ را بزن.</p><a data-ws-download hidden class="ws-tool ws-download-button">دانلود نسخهٔ ذخیره‌شده</a>';
    // The upload panel reports the account's own ceilings, read from the same
    // plan table the server enforces on upload, so the number a reader sees is
    // never a fixed guess that disagrees with the request that will be refused.
    $uploadLimits=ws_limits(ws_user_limits((int)$u['id']));
    echo '<section class="ws-upload-panel" data-ws-upload-panel data-ws-limit-file="'.$uploadLimits['file'].'" data-ws-limit-project="'.$uploadLimits['project'].'" aria-labelledby="ws-upload-title">'
        .'<header class="ws-upload-panel__head"><h3 id="ws-upload-title">افزودن فایل به پروژه</h3><p class="ws-upload-panel__hint">فایل‌ها از رایانهٔ خودت انتخاب می‌شوند؛ مجموعهٔ ZIP هم پشتیبانی می‌شود.</p></header>'
        .'<div class="ws-upload-actions"><button type="button" class="ws-tool ws-tool--primary ws-upload-add" data-ws-upload-open><span aria-hidden="true">+</span> افزودن فایل به پروژه</button><button type="button" class="ws-tool" data-ws-zip-open>بارگذاری مجموعهٔ ZIP</button>'
        .'<input class="ws-upload-input" data-ws-upload type="file" multiple accept=".py,.ipynb,.csv,.json,.txt,.md,.png,.joblib,.pkl,.npy,.npz">'
        .'<input class="ws-upload-input" data-ws-zip type="file" accept=".zip"></div>'
        .'<p class="ws-upload-empty" data-ws-upload-empty>هنوز فایلی برای بارگذاری انتخاب نشده است.</p>'
        .'<ul class="ws-upload-list" data-ws-upload-list aria-live="polite" aria-label="فایل‌های انتخاب‌شده"></ul>'
        .'<p class="ws-upload-note" data-ws-upload-note>فایل هم‌نام با فایل موجود پروژه، جایگزین می‌شود؛ جزئیات و اعتبارسنجی روی سرور انجام می‌شود.</p>'
        .'<button type="button" class="ws-tool ws-tool--primary ws-upload-submit" data-ws-action="upload" disabled><span class="ws-action-label">بارگذاری فایل‌های انتخابی</span></button>'
        .'</section>';
    // The catalogue is a page of its own, so this is a link that looks and
    // behaves like the panel's other controls: full width, one line, and a
    // real destination rather than a label that only reads like a button.
    echo '<nav class="ws-explorer__links" aria-label="ابزارهای دیگر"><a class="ws-tool ws-explorer__link" href="/dashboard/challenges">'.panel_icon('flag',15).'<span>همهٔ چالش‌ها</span></a></nav>';
    echo '</section>';

    // Search view (Professional): the same endpoint and result renderer the
    // editor's search dialog uses, placed where an IDE keeps project search.
    echo '<section class="ws-side-view" data-ws-side="search" aria-label="جست‌وجو در پروژه" hidden>';
    // The field explains itself: its placeholder carries the words that used to
    // sit above it as a caption, so the input is the full width of the view and
    // the case switch reads underneath it instead of beside a squeezed box.
    echo '<form class="ws-side-search" data-ws-side-search><label class="ws-side-search__caption" for="ws-side-search-input">جست‌وجو در فایل‌های پروژه</label><input id="ws-side-search-input" class="ws-side-search__input" data-ws-side-search-input dir="auto" maxlength="80" autocomplete="off" spellcheck="false" placeholder="جست‌وجو در کد پایتون، نوتبوک و فایل CSV"><label class="ws-check ws-side-search__case"><input type="checkbox" data-ws-side-search-case> حساس به حروف بزرگ و کوچک</label><button type="submit" class="ws-tool ws-tool--primary ws-side-search__go">جست‌وجو</button></form>';
    echo '<p class="ws-side-search__status" data-ws-side-search-status role="status" aria-live="polite">فایل‌های پایتون، نوتبوک و CSV همین پروژه بررسی می‌شوند.</p>';
    echo '<ol class="ws-editor-search-results ws-side-search__results" data-ws-side-search-results></ol>';
    echo '<div class="ws-side-lock" data-ws-side-search-lock hidden><p>جست‌وجوی سراسری در پروژه ویژهٔ پلن پرو است.</p><a href="/courses#plans">ارتقا به پرو</a></div>';
    echo '</section>';

    // Resource usage view: real numbers from the same snapshot the dock used.
    echo '<section class="ws-side-view" data-ws-side="resources" aria-label="مصرف منابع" hidden><div class="ws-pane ws-pane--side" id="ws-pane-resources" role="tabpanel" data-ws-pane="resources"><div class="ws-resources" data-ws-resources><p class="ws-resources__status" data-ws-resources-status role="status" aria-live="polite">در حال خواندن مصرف منابع…</p><div data-ws-plan-card hidden></div><div class="ws-meter-grid" data-ws-meters></div><dl class="ws-resource-facts" data-ws-resource-facts></dl><div class="ws-resources__foot"><a class="ws-text-link" href="/courses#plans">پلن‌ها و ارتقا</a><button type="button" class="ws-tool" data-ws-resources-refresh>به‌روزرسانی</button></div></div></div></section>';
    echo '</aside>';

    echo '<div class="ws-resizer" data-ws-resize="sidebar" role="separator" aria-orientation="vertical" aria-label="تغییر عرض نوار کناری" tabindex="0"></div>';

    echo '<section class="ws-main" aria-label="ویرایشگر کد"><div class="ws-tabstrip"><div class="ws-tabbar__tools" role="group" aria-label="مدیریت تب‌ها"><button type="button" class="ws-tool ws-tool--icon" data-ws-tabbar-more aria-haspopup="menu" aria-expanded="false" title="مدیریت تب‌های باز" aria-label="مدیریت تب‌های باز">'.panel_icon('more',16).'</button>'.$proControl('close-others','editor.close_other_tabs','بستن سایر تب‌ها','close').$proControl('reopen-tab','editor.reopen_closed_tab','بازگشایی تب بسته‌شده','refresh').'</div><div class="ws-tabbar" role="tablist" aria-label="فایل‌های باز" data-ws-file-tabs></div></div><div class="ws-toolbar" role="toolbar" aria-label="ابزارهای ویرایشگر"><div class="ws-toolbar__group ws-toolbar__group--tools"><button type="button" class="ws-tool ws-tool--primary ws-tool--icon" data-ws-action="save" disabled title="ذخیره (Ctrl/Cmd+S)" aria-label="ذخیره"><span class="ws-icon" aria-hidden="true">'.panel_icon('save',20).'</span><span class="ws-action-label">ذخیره</span></button><button type="button" class="ws-tool ws-tool--run ws-tool--icon" data-ws-action="run" disabled title="اجرای فایل" aria-label="اجرای فایل"><span class="ws-icon" aria-hidden="true">'.panel_icon('play',20).'</span><span class="ws-action-label">اجرا</span></button><button type="button" class="ws-tool ws-tool--danger ws-tool--icon" data-ws-action="cancel" disabled title="توقف اجرا" aria-label="توقف اجرا"><span class="ws-icon" aria-hidden="true">'.panel_icon('stop',20).'</span><span class="ws-action-label">توقف</span></button><span class="ws-toolbar__sep" aria-hidden="true"></span><button type="button" class="ws-tool ws-tool--icon" data-ws-action="commit" disabled title="ثبت یک کامیت از وضعیت فعلی پروژه" aria-label="ثبت کامیت">'.panel_icon('commit',20).'</button>'.$proControl('split','editor.split_view','ویرایشگر دوقسمتی','split').$proControl('diff','editor.diff_view','مقایسهٔ نسخه‌ها','diff').$proControl('minimap','editor.minimap','نقشهٔ کد','minimap').'</div><div class="ws-toolbar__group ws-toolbar__group--opts"><button type="button" class="ws-tool ws-tool--icon ws-toolbar__more-btn" data-ws-toolbar-more aria-haspopup="menu" aria-expanded="false" aria-controls="ws-toolbar-more" title="ابزارهای بیشتر ویرایشگر" aria-label="ابزارهای بیشتر ویرایشگر">'.panel_icon('more',20).'</button><div class="ws-toolbar__more" id="ws-toolbar-more" data-ws-toolbar-more-panel role="menu" aria-label="ابزارهای بیشتر ویرایشگر" hidden><button type="button" class="ws-menu-item" role="menuitem" data-ws-action="versions" disabled title="تاریخچهٔ نسخه‌ها" aria-label="تاریخچهٔ نسخه‌ها">'.panel_icon('version',18).'<span>تاریخچهٔ نسخه‌ها</span></button><button type="button" class="ws-menu-item" role="menuitem" data-ws-action="find" aria-pressed="false" title="جستجو در فایل (Ctrl/Cmd+F)" aria-label="جستجو در فایل" disabled>'.panel_icon('search',18).'<span>جستجو در فایل</span></button>'.$menuControl('search-files','editor.search_across_files','جست‌وجو در پروژه','search-files').$menuControl('snippets','editor.code_snippets','قطعه‌کد','snippets').$menuControl('format','editor.python_formatting','قالب‌بندی','format').$menuControl('select-occurrences','editor.select_all_occurrences','همهٔ تکرارها','occurrences').$menuControl('settings','editor.advanced_settings','تنظیمات ویرایشگر','settings').'</div><label class="ws-font" title="اندازهٔ قلم ویرایشگر">Aa<select data-ws-font aria-label="اندازهٔ قلم ویرایشگر"'.($editorPro ? '' : ' disabled title="اندازهٔ قلم قابلیت پلن پرو است"').'><option value="13">۱۳</option><option value="15" selected>۱۵</option><option value="17">۱۷</option><option value="20">۲۰</option></select></label><label class="ws-font">تم<select data-ws-theme aria-label="تم ویرایشگر"><option value="light">روشن</option><option value="dark">تیره</option></select></label></div></div>'
        .($editorPro ? '' : '<p class="ws-toolbar__lock" data-ws-editor-lock role="status" title="جست‌وجو در پروژه، قطعه‌کد، قالب‌بندی، ویرایشگر دوقسمتی، مقایسهٔ نسخه‌ها، انتخاب همهٔ تکرارها، نقشهٔ کد و تنظیمات پیشرفته در پلن پرو فعال‌اند.">این ابزارها در پلن پرو فعال‌اند: جست‌وجو در پروژه، قطعه‌کد، قالب‌بندی، ویرایشگر دوقسمتی، مقایسهٔ نسخه‌ها، انتخاب همهٔ تکرارها، نقشهٔ کد و تنظیمات پیشرفته. <a href="/courses#plans">ارتقا به پرو</a></p>');
    echo '<div class="ws-editor-host"><div class="ws-findbar" data-ws-findbar hidden role="dialog" aria-modal="false" aria-label="جستجو و جایگزینی"><div class="ws-findbar__head"><button type="button" class="ws-findbar__close" data-ws-find-close aria-label="بستن جستجو">✕</button><span class="ws-findbar__count" data-ws-find-count role="status" aria-live="polite"></span></div><div class="ws-findbar__fields"><label class="ws-findbar__field"><span class="ws-findbar__glyph" aria-hidden="true">'.panel_icon('search',16).'</span><input data-ws-find-input dir="ltr" maxlength="200" autocomplete="off" spellcheck="false" placeholder="جستجو در فایل" aria-label="متن جستجو"></label><label class="ws-findbar__field ws-findbar__field--replace"><span class="ws-findbar__glyph" aria-hidden="true">'.panel_icon('refresh',16).'</span><input data-ws-replace-input dir="ltr" maxlength="200" autocomplete="off" spellcheck="false" placeholder="جایگزینی با" aria-label="متن جایگزین"></label></div><div class="ws-findbar__foot"><div class="ws-findbar__modes" data-ws-find-modes role="group" aria-label="حالت‌های جستجوی پیشرفته"'.($editorFeatures && isset($editorFeatures['editor.advanced_find_replace']) ? '' : ' hidden').'><label class="ws-check"><input type="checkbox" data-ws-find-case> حساس به حروف</label><label class="ws-check"><input type="checkbox" data-ws-find-word> کلمهٔ کامل</label><label class="ws-check"><input type="checkbox" data-ws-find-regex> عبارت باقاعده</label></div><div class="ws-findbar__actions"><button type="button" class="ws-tool" data-ws-find-prev>قبلی</button><button type="button" class="ws-tool" data-ws-find-next>بعدی</button><button type="button" class="ws-tool ws-findbar__replace" data-ws-replace-one disabled>جایگزینی</button><button type="button" class="ws-tool" data-ws-replace-all disabled>همه</button></div></div></div>';
    // Breadcrumbs and the sticky block header read the same buffer the editor
    // shows; they are hidden until a Python file is open.
    echo '<nav class="ws-crumbs" data-ws-breadcrumbs dir="ltr" aria-label="مسیر فایل و ساختار کد" hidden></nav>';
    echo '<div class="ws-sticky" data-ws-sticky dir="ltr" aria-hidden="true" hidden></div>';
    echo '<div class="ws-editor-scroll" data-ws-code-wrap dir="ltr" data-theme="light"><div class="ws-gutter" aria-hidden="true"><pre data-ws-lines aria-hidden="true">1</pre></div><div class="ws-code-area"><pre class="ws-highlight" aria-hidden="true"><code dir="ltr" data-ws-highlight></code></pre><textarea id="ws-code" data-ws-code spellcheck="false" autocapitalize="off" autocomplete="off" autocorrect="off" wrap="off" disabled dir="ltr" aria-label="ویرایشگر کد و متن فایل"></textarea></div><div class="ws-minimap" data-ws-minimap hidden aria-hidden="true"><canvas data-ws-minimap-canvas></canvas></div></div><div class="ws-split" data-ws-split hidden></div><div class="ws-image-preview" data-ws-image-preview hidden><img data-ws-image alt="پیش‌نمایش تصویر انتخاب‌شده از پروژه"><p>تصویر ذخیره‌شدهٔ پروژه؛ برای دریافت نسخهٔ اصلی از لینک دانلود استفاده کن.</p><button type="button" class="ws-image-preview__back" data-ws-image-back>بازگشت به ویرایشگر</button></div></div>';
    ws_notebook_view($id,$definition);
    echo '<div class="ws-editor-status" data-ws-statusbar>'
        .'<span class="ws-statusbar__side"><span class="ws-statusbar__file" data-ws-editor-status>Python · UTF-8</span><span class="ws-cursor" data-ws-cursor>Ln 1, Col 1</span><span class="ws-statusbar__kernel" data-ws-kernel hidden></span></span>'
        .'<span class="ws-statusbar__side"><span class="ws-state ws-statusbar__sync" data-ws-sync role="status" aria-live="polite" data-state="loading">در حال بارگذاری وضعیت ذخیره…</span><span class="ws-status-hint" title="ذخیرهٔ فایل با Ctrl/Cmd + S">Ctrl/Cmd + S ذخیره</span></span>'
        .'</div>';
    // The file Run will execute is read, not typed: it is the file in the pane
    // that owns the caret, so the runbar can never point at a different file
    // than the one on screen.
    echo '<div class="ws-runbar"><p class="ws-run-target" data-ws-run-target><span class="ws-run-target__label">فایل اجرا</span><span class="ws-run-target__file" data-ws-run-file dir="ltr" data-state="idle">—</span></p><p class="ws-entry-note" data-ws-entry-note></p>'.($definition?'<button type="button" class="ws-tool ws-assess-button" data-ws-action="assess" disabled>ارزیابی چالش</button>':'').'<button type="button" class="ws-tool" data-ws-action="reload" disabled>بازخوانی از سرور</button></div>';
    // Editor dialogs. They are rendered for every account but only reachable
    // from a control the plan unlocks; each action they trigger is gated again
    // on the server.
    echo '<dialog class="ws-editor-dialog" data-ws-goto-dialog aria-labelledby="ws-goto-title"><form method="dialog" class="ws-editor-dialog__form"><h2 id="ws-goto-title">رفتن به خط</h2><label class="ws-editor-dialog__field"><span>شمارهٔ خط</span><input data-ws-goto-input type="number" min="1" step="1" inputmode="numeric" dir="ltr" required></label><p class="ws-editor-dialog__note" data-ws-goto-note role="status"></p><div class="ws-editor-dialog__actions"><button type="submit" value="cancel" class="ws-tool">انصراف</button><button type="button" class="ws-tool ws-tool--primary" data-ws-goto-go>برو</button></div></form></dialog>';
    echo '<dialog class="ws-editor-dialog ws-editor-dialog--wide" data-ws-editor-search aria-labelledby="ws-editor-search-title"><form method="dialog" class="ws-editor-dialog__form"><h2 id="ws-editor-search-title">جست‌وجو در فایل‌های پروژه</h2><div class="ws-editor-search__row"><input class="ws-editor-search__input" data-ws-editor-search-input dir="auto" maxlength="80" autocomplete="off" spellcheck="false" placeholder="جست‌وجو در کد پایتون، نوتبوک و فایل CSV" aria-label="متن جست‌وجو"><label class="ws-check ws-editor-search__case"><input type="checkbox" data-ws-editor-search-case> حساس به حروف بزرگ و کوچک</label></div><p class="ws-editor-dialog__note" data-ws-editor-search-status role="status" aria-live="polite"></p><ol class="ws-editor-search-results" data-ws-editor-search-results></ol><div class="ws-editor-dialog__actions"><button type="submit" value="cancel" class="ws-tool">بستن</button><button type="button" class="ws-tool ws-tool--primary" data-ws-editor-search-go>جست‌وجو</button></div></form></dialog>';
    echo '<dialog class="ws-editor-dialog" data-ws-snippets aria-labelledby="ws-snippets-title"><div class="ws-editor-dialog__form"><h2 id="ws-snippets-title">قطعه‌کدهای پایتون</h2><p class="ws-editor-dialog__note">قطعه در محل نشانگر درج می‌شود و تا ذخیره، تغییر ذخیره‌نشده می‌ماند.</p><ul class="ws-snippet-list" data-ws-snippet-list></ul><div class="ws-editor-dialog__actions"><button type="button" class="ws-tool" data-ws-snippets-close>بستن</button></div></div></dialog>';
    echo '<dialog class="ws-editor-dialog" data-ws-editor-settings aria-labelledby="ws-settings-title"><form method="dialog" class="ws-editor-dialog__form"><h2 id="ws-settings-title">تنظیمات پیشرفتهٔ ویرایشگر</h2><div class="ws-settings-grid"><label class="ws-editor-dialog__field"><span>اندازهٔ قلم</span><select data-ws-setting="font_size"><option value="12">۱۲</option><option value="13">۱۳</option><option value="14">۱۴</option><option value="15">۱۵</option><option value="16">۱۶</option><option value="17">۱۷</option><option value="18">۱۸</option><option value="20">۲۰</option></select></label><label class="ws-editor-dialog__field"><span>اندازهٔ Tab</span><select data-ws-setting="tab_size"><option value="2">۲</option><option value="4">۴</option><option value="8">۸</option></select></label></div><div class="ws-settings-flags"><label class="ws-check"><input type="checkbox" data-ws-setting="minimap"> نقشهٔ کلی کد</label><label class="ws-check"><input type="checkbox" data-ws-setting="word_wrap"> شکستن خطوط بلند (پیشرفته)</label><label class="ws-check"><input type="checkbox" data-ws-setting="line_highlight"> برجسته‌سازی خط جاری</label><label class="ws-check"><input type="checkbox" data-ws-setting="bracket_colors"> رنگ‌بندی جفت پرانتزها</label><label class="ws-check"><input type="checkbox" data-ws-setting="whitespace"> نمایش فاصله‌ها</label><label class="ws-check"><input type="checkbox" data-ws-setting="sticky_scroll"> عنوان چسبان بلوک</label><label class="ws-check"><input type="checkbox" data-ws-setting="breadcrumbs"> مسیر و ساختار فایل</label></div><p class="ws-editor-dialog__note" data-ws-settings-status role="status" aria-live="polite"></p><div class="ws-editor-dialog__actions"><button type="submit" value="cancel" class="ws-tool">بستن</button><button type="button" class="ws-tool ws-tool--primary" data-ws-settings-save>ذخیرهٔ تنظیمات</button></div></form></dialog>';
    if ($definition) {
        echo '<details class="ws-guide" data-ws-guide><summary>راهنمای چالش · '.h($definition['title']).'</summary><p>'.h($definition['goal']).'</p><ul>';
        foreach ($definition['criteria'] as $criterion) echo '<li>'.h($criterion).'</li>';
        echo '</ul><p>پس از پیاده‌سازی در فایل اصلی پروژه (نوتبوک یا main.py)، «ارزیابی چالش» را بزنید. '.fa($definition['xp']).' XP فقط برای اولین ارزیابی موفق ثبت می‌شود.</p><a class="ws-text-link" href="/project/'.((int)$row['catalog_index']-100).'">راهنمای کامل و مثال ورودی و خروجی</a></details>';
    }
    if ($row['template_id']) {
        $instructions=q('SELECT instructions FROM workspace_templates WHERE id=?',[$row['template_id']])->fetchColumn();
        echo '<details class="ws-guide"><summary>راهنمای تمرین</summary><p>'.nl2br(h((string)$instructions)).'</p></details>';
    }
    echo '</section>';

    echo '<div class="ws-resizer" data-ws-resize="bottom" role="separator" aria-orientation="horizontal" aria-label="تغییر ارتفاع پنل پایین" tabindex="0"></div>';
    echo '<section class="ws-bottom" id="ws-bottom" data-ws-bottom aria-label="پنل پایین"><div class="ws-bottom__tabs" role="tablist" aria-label="پنل‌های Workspace"><button type="button" role="tab" id="ws-tab-terminal" aria-selected="true" aria-controls="ws-pane-terminal" data-ws-bt="terminal">Terminal</button><button type="button" role="tab" id="ws-tab-output" aria-selected="false" aria-controls="ws-pane-output" tabindex="-1" data-ws-bt="output">Output</button><button type="button" role="tab" id="ws-tab-problems" aria-selected="false" aria-controls="ws-pane-problems" tabindex="-1" data-ws-bt="problems">Problems <span class="ws-badge" data-ws-problem-count>۰</span></button><button type="button" role="tab" id="ws-tab-versions" aria-selected="false" aria-controls="ws-pane-versions" tabindex="-1" data-ws-bt="versions">تاریخچه</button><button type="button" role="tab" id="ws-tab-datasets" aria-selected="false" aria-controls="ws-pane-datasets" tabindex="-1" data-ws-bt="datasets">دیتاست</button><button type="button" role="tab" id="ws-tab-charts" aria-selected="false" aria-controls="ws-pane-charts" tabindex="-1" data-ws-bt="charts">نمودارها <span class="ws-badge" data-ws-chart-count>۰</span></button><span class="ws-dock__view" data-ws-dock-view hidden></span><button type="button" class="ws-bottom__icon" data-ws-action="project-settings" title="تنظیمات و مدیریت پروژه" aria-label="تنظیمات و مدیریت پروژه">'.panel_icon('settings',15).'</button><button type="button" class="ws-bottom__size" data-ws-bottom-size title="تغییر اندازهٔ پنل" aria-label="تغییر اندازهٔ پنل پایین">'.panel_icon('chevron-down',15).'</button><button type="button" class="ws-bottom__close" data-ws-bottom-close aria-label="بستن پنل پایین">'.panel_icon('close',15).'</button></div><div class="ws-bottom__body">';

    // The terminal pane. Every data-ws-term-* hook is part of the panel's
    // contract with workspace.js and its UI test; the redesign only adds
    // structure around them. The guide link carries the active project so the
    // Help Center can offer a way back to this exact workspace.
    $termGuide='/dashboard/help/workspace-terminal?project='.$id;
    echo '<div class="ws-pane ws-pane--term" id="ws-pane-terminal" role="tabpanel" aria-labelledby="ws-tab-terminal" data-ws-pane="terminal" data-ws-term>';
    echo '<header class="ws-termbar"><div class="ws-term-id"><span class="ws-term-id__icon" aria-hidden="true">'.panel_icon('terminal',18).'</span><span class="ws-term-id__text"><strong class="ws-term-id__title">ترمینال پروژه</strong></span></div>';
    echo '<span class="ws-term-badge" data-ws-term-session role="status" aria-live="polite" data-state="closed">نشست: ایجاد نشده</span>';
    echo '<span class="ws-term-meta-line"><span class="ws-term-fact">وضعیت <b data-ws-term-process data-state="idle">آماده</b></span></span>';
    echo '<div class="ws-term-actions"><button type="button" class="ws-tool" data-ws-term-connect>اتصال</button><button type="button" class="ws-tool" data-ws-term-reconnect title="بازگشت به نشست قبلی همین پروژه">اتصال دوباره</button><button type="button" class="ws-tool" data-ws-term-disconnect disabled>قطع</button><button type="button" class="ws-tool" data-ws-term-copy>کپی خروجی</button><button type="button" class="ws-tool" data-ws-term-clear>پاک‌کردن</button><button type="button" class="ws-tool ws-tool--danger" data-ws-term-stop disabled><span aria-hidden="true">■</span> توقف</button><a class="ws-term-guide" href="'.h($termGuide).'">'.panel_icon('note',16).'<span>راهنمای ترمینال</span></a></div></header>';
    echo '<div class="ws-term-locked" data-ws-term-locked hidden><h3>ترمینال در پلن فعلی شما فعال نیست</h3><p data-ws-term-lockedText>ترمینال اختصاصی Python در پلن پرو فعال است.</p><a href="/courses#plans">مشاهدهٔ پلن‌ها و ارتقا</a></div>';
    echo '<p class="ws-term-status" data-ws-term-status role="status" aria-live="polite" hidden></p>';
    echo '<div class="ws-term-body" data-ws-term-body><div class="ws-term-viewport"><pre class="ws-term-log" data-ws-term-log dir="ltr" tabindex="0" aria-label="خروجی ترمینال، جهت چپ به راست"></pre>';
    echo '<div class="ws-term-empty" data-ws-term-empty><span class="ws-term-empty__icon" aria-hidden="true">'.panel_icon('terminal',22).'</span><h3>ترمینال آماده است</h3><p>برای شروع «اتصال» را بزن، بعد یک فرمان پایتون بنویس؛ هر فرمان در محیط ایزوله و بدون شبکه اجرا می‌شود.</p><div class="ws-term-empty__chips" role="group" aria-label="فرمان‌های پیشنهادی"><button type="button" data-ws-term-suggest="'.h('print("Hello NOVENTIX")').'" disabled>print("Hello NOVENTIX")</button><button type="button" data-ws-term-suggest="python main.py" disabled>python main.py</button><button type="button" data-ws-term-suggest="help" disabled>help</button></div></div>';
    echo '<button type="button" class="ws-term-jump" data-ws-term-jump hidden>↓ پایان</button></div>';
    echo '<form class="ws-term-form" data-ws-term-form><span class="ws-term-prompt" aria-hidden="true" dir="ltr"><span data-ws-term-path>/workspace</span><b>$</b></span><label class="sr-only" for="ws-command">فرمان ترمینال</label><input id="ws-command" data-ws-command dir="ltr" maxlength="2000" autocomplete="off" autocapitalize="off" spellcheck="false" autocorrect="off" placeholder="python main.py" aria-describedby="ws-terminal-help" disabled><button type="submit" class="ws-term-run" data-ws-term-submit disabled title="اجرا" aria-label="اجرا"><span class="ws-term-run__icon" aria-hidden="true">'.panel_icon('play',16).'</span><span class="ws-term-run__label">اجرا</span></button></form>';
    echo '<p class="ws-term-help" id="ws-terminal-help">فرمان‌ها داخل Runtime ایزوله و از ریشهٔ پروژه اجرا می‌شوند. سرور هر فرمان را بر اساس پلن بررسی می‌کند. <a href="'.h($termGuide).'">راهنمای کامل ترمینال</a></p></div></div>';

    echo '<div class="ws-pane" id="ws-pane-output" role="tabpanel" aria-labelledby="ws-tab-output" data-ws-pane="output" hidden><div class="ws-outbar"><span class="ws-state" data-ws-run-state role="status" data-state="idle">اجرا نشده</span><span class="ws-budget" data-ws-budget role="status">سهمیهٔ اجرا —</span><div class="ws-outbar__actions"><button type="button" class="ws-tool" data-ws-action="copy-output">کپی خروجی</button><button type="button" class="ws-tool" data-ws-action="clear-output">پاک‌کردن خروجی</button><button type="button" class="ws-tool" data-ws-action="apply" disabled>ذخیرهٔ خروجی‌ها</button></div></div><div class="ws-runtime" data-ws-runtime data-state="checking" role="status" aria-live="polite">در حال بررسی اتصال به موتور Python…</div><div class="ws-subtabs" role="tablist" aria-label="نتیجهٔ اجرا"><button type="button" role="tab" id="ws-sub-output" aria-selected="true" aria-controls="ws-out-result" data-ws-sub="result">خروجی و خطا</button><button type="button" role="tab" id="ws-sub-plots" aria-selected="false" aria-controls="ws-out-plots" tabindex="-1" data-ws-sub="plots">نمودارها <span data-ws-plot-count>۰</span></button></div><div id="ws-out-result" role="tabpanel" aria-labelledby="ws-sub-output" data-ws-subpane="result"><pre class="ws-output" data-ws-output dir="ltr" tabindex="0" aria-label="خروجی استاندارد اجرا"></pre><div class="ws-error-output" data-ws-error-panel hidden><h3>خطا و پیام‌های تشخیصی</h3><pre data-ws-errors dir="ltr" tabindex="0"></pre></div><section class="ws-assessment" data-ws-assessment hidden aria-live="polite"><h3 data-ws-assessment-title>نتیجهٔ ارزیابی</h3><ul data-ws-checks></ul><button type="button" class="ws-tool" data-ws-assessment-open>جزئیات معیارها</button></section></div><div id="ws-out-plots" role="tabpanel" aria-labelledby="ws-sub-plots" data-ws-subpane="plots" hidden><div class="ws-plot-grid" data-ws-plots><p class="ws-plots-empty">هنوز نموداری اجرا نشده است؛ با plt.show() یا plt.savefig() شروع کن.</p></div></div></div>';

    echo '<div class="ws-pane" id="ws-pane-problems" role="tabpanel" aria-labelledby="ws-tab-problems" data-ws-pane="problems" hidden><p class="ws-pane__lead">خطاهای آخرین اجرا و هشدارهای ویرایشگر. روی هر مورد بزن تا خط مربوطه باز شود.</p><div class="ws-problems__head" data-ws-problems-head><ul class="ws-problems__counts" data-ws-problem-counts aria-label="شمارش خطا و هشدار"><li class="ws-problem-count" data-severity="error" hidden><b>۰</b> خطا</li><li class="ws-problem-count" data-severity="warning" hidden><b>۰</b> هشدار</li><li class="ws-problem-count" data-severity="info" hidden><b>۰</b> اطلاع</li><li class="ws-problem-count" data-severity="total"><b>۰</b> مورد</li></ul><button type="button" class="ws-tool ws-problems__toggle" data-ws-problems-toggle aria-expanded="false" hidden>نمایش همهٔ موارد</button></div><p class="ws-problems__summary" data-ws-problems-summary role="status" aria-live="polite">شمارش خطاها و هشدارها</p><ul class="ws-problems" data-ws-problems data-collapsed="false"></ul></div>';

    echo '<div class="ws-pane ws-pane--versions" id="ws-pane-versions" role="tabpanel" aria-labelledby="ws-tab-versions" data-ws-pane="versions" dir="rtl"><div class="ws-versions" data-ws-versions><header class="ws-versions__head"><div class="ws-versions__title"><h2>تاریخچهٔ نسخه‌ها</h2><p class="ws-versions__lead">هر کامیت یک Snapshot تغییرناپذیر از پروژه است؛ جزئیات هر کامیت را باز کن و دو نسخه را با هم مقایسه کن.</p></div><div class="ws-versions__tools"><p class="ws-versions-status" role="status" aria-live="polite" data-ws-versions-status></p><button type="button" class="ws-tool" data-ws-versions-refresh>به‌روزرسانی</button></div></header><div class="ws-history-tabs" role="tablist" aria-label="نمای تاریخچه"><button type="button" role="tab" class="ws-history-tab" data-ws-history-tab="commits" aria-selected="true" aria-controls="ws-history-commits">کامیت‌ها</button><button type="button" role="tab" class="ws-history-tab" data-ws-history-tab="versions" aria-selected="false" aria-controls="ws-history-versions" tabindex="-1">همهٔ نسخه‌ها</button></div><div data-ws-versions-locked hidden></div><div class="ws-commits" id="ws-history-commits" role="tabpanel" aria-label="کامیت‌ها" data-ws-history-commits><p class="ws-versions-status" role="status" aria-live="polite" data-ws-commits-status></p><div class="ws-commits__body" data-ws-commits-body hidden><div class="ws-commits__list"><ol class="ws-commit-list" data-ws-commit-list></ol><button type="button" class="ws-tool ws-commits__more" data-ws-commits-more hidden>کامیت‌های قدیمی‌تر</button></div><section class="ws-commit-detail" data-ws-commit-detail hidden aria-live="polite"><div class="ws-commit-detail__head"><div class="ws-commit-detail__heading"><h3 data-ws-commit-title>جزئیات کامیت</h3><span class="ws-version-badge" data-ws-commit-badge></span></div><div class="ws-commit-detail__actions"><button type="button" class="ws-tool ws-tool--danger" data-ws-commit-restore disabled>بازیابی این کامیت</button><button type="button" class="ws-tool ws-tool--primary" data-ws-commit-compare>مقایسه با کامیت دیگر</button><button type="button" class="ws-tool" data-ws-commit-back>بازگشت به فهرست</button></div></div><p class="ws-commit-restore-note" data-ws-commit-restore-note></p><dl class="ws-commit-facts" data-ws-commit-facts></dl><p class="ws-commit-snapshot" data-ws-commit-snapshot role="status"></p><h4 class="ws-commit-entries__title" data-ws-commit-entries-title hidden>فایل‌ها و پوشه‌های این Snapshot</h4><ul class="ws-commit-entries" data-ws-commit-entries></ul></section></div><section class="ws-compare" data-ws-compare aria-labelledby="ws-compare-title"><div class="ws-compare__head"><h3 id="ws-compare-title">مقایسهٔ دو کامیت</h3><p class="ws-compare__hint" data-ws-compare-hint role="status" aria-live="polite">دو کامیت متفاوت را از فهرست انتخاب کنید.</p></div><div class="ws-compare__bar"><label class="ws-compare__field"><span>نسخهٔ پایه</span><select data-ws-compare-from aria-label="نسخهٔ پایه"></select></label><button type="button" class="ws-tool ws-compare__swap" data-ws-compare-swap aria-label="جابه‌جایی دو نسخه"><span class="ws-icon" aria-hidden="true">⇄</span></button><label class="ws-compare__field"><span>نسخهٔ مقابل</span><select data-ws-compare-to aria-label="نسخهٔ مقابل"></select></label><button type="button" class="ws-tool ws-tool--primary ws-compare__go" data-ws-compare-go disabled>مقایسه</button></div><div class="ws-compare__result" data-ws-compare-result hidden><p class="ws-compare__versus" data-ws-compare-versus></p><div class="ws-compare__summary" data-ws-compare-summary></div><div class="ws-compare__filters" role="group" aria-label="فیلتر نوع تغییر" data-ws-compare-filters></div><div class="ws-compare__layout"><div class="ws-compare__files"><ol class="ws-change-list" data-ws-compare-files></ol><p class="ws-compare__note" data-ws-compare-note hidden></p></div><section class="ws-compare__diff" aria-label="تفاوت فایل انتخاب‌شده"><header class="ws-compare__diff-head"><h4 data-ws-compare-file-title>تفاوت فایل</h4><span class="ws-change-tag" data-ws-compare-file-tag hidden></span></header><p class="ws-compare__diff-status" data-ws-compare-file-status role="status"></p><div class="ws-diff-view" data-ws-compare-diff hidden dir="ltr" role="region" tabindex="0" aria-label="تفاوت خط‌به‌خط"></div></section></div></div></section></div><div class="ws-versions__body" id="ws-history-versions" role="tabpanel" aria-label="همهٔ نسخه‌ها" data-ws-versions-body hidden><ol class="ws-timeline" data-ws-timeline></ol><section class="ws-version-detail" data-ws-version-detail hidden aria-live="polite"><div class="ws-version-detail-head"><h3 data-ws-version-title>محتوای نسخه</h3><span class="ws-version-badge" data-ws-version-badge></span></div><div class="ws-version-files" data-ws-version-files></div><pre class="ws-version-preview" data-ws-version-preview dir="ltr" tabindex="0" aria-label="محتوای فایل انتخاب‌شده در این نسخه"></pre><div class="ws-version-actions"><button type="button" class="ws-tool ws-version-action" data-ws-compare-open disabled>مشاهدهٔ وضعیت فعلی</button><button type="button" class="ws-tool ws-tool--primary ws-version-action" data-ws-restore-open disabled>بازیابی این نسخه</button></div><div class="ws-version-diff" data-ws-diff hidden dir="ltr" role="region" aria-label="تفاوت این نسخه با وضعیت فعلی"></div><div class="ws-version-restore"><p class="ws-version-restore-note" data-ws-restore-note></p></div></section></div><dialog class="ws-restore-dialog" data-ws-restore-dialog aria-labelledby="ws-restore-title"><form method="dialog"><h2 id="ws-restore-title">جایگزینی محتوای فعلی با این نسخه؟</h2><p class="ws-restore-warning" data-ws-restore-warning></p><p class="ws-restore-detail">نسخه <strong data-ws-restore-target></strong></p><p class="ws-restore-snapshot">وضعیت فعلی پروژه پیش از جایگزینی به‌صورت Snapshot نگهداری می‌شود و نسخه‌های قبلی حذف نمی‌شوند.</p><p class="ws-restore-result" role="status" aria-live="assertive" data-ws-restore-result hidden></p><div class="ws-restore-actions"><button type="submit" value="cancel" class="ws-tool" data-ws-restore-cancel>انصراف</button><button type="button" class="ws-restore-confirm" data-ws-restore-confirm>بازیابی نسخه</button></div></form></dialog><dialog class="ws-restore-dialog" data-ws-commit-restore-dialog aria-labelledby="ws-commit-restore-title"><form method="dialog"><h2 id="ws-commit-restore-title">جایگزینی فایل‌های پروژه با این کامیت؟</h2><p class="ws-restore-warning">فایل‌های فعلی پروژه با محتوای این کامیت جایگزین می‌شوند. فایل‌ها و پوشه‌هایی که پس از این کامیت ساخته شده‌اند از پروژهٔ زنده حذف می‌شوند.</p><dl class="ws-restore-facts" data-ws-commit-restore-facts></dl><p class="ws-restore-history">تاریخچهٔ کامیت‌ها دست‌نخورده می‌ماند: هیچ کامیتی حذف یا بازنویسی نمی‌شود و این بازیابی خودش کامیت جدید نمی‌سازد. این عمل از همین صفحه به‌سادگی برگشت‌پذیر نیست؛ برای بازگشت باید کامیت دیگری را بازیابی کنید.</p><div class="ws-restore-plan" data-ws-commit-restore-plan role="status" aria-live="polite"></div><p class="ws-restore-result" role="status" aria-live="assertive" data-ws-commit-restore-result hidden></p><div class="ws-restore-actions"><button type="submit" value="cancel" class="ws-tool" data-ws-commit-restore-cancel>انصراف</button><button type="button" class="ws-restore-confirm" data-ws-commit-restore-confirm disabled>بازیابی این کامیت</button></div></form></dialog></div></div>';

    echo '<div class="ws-pane ws-pane--library" id="ws-pane-datasets" role="region" aria-label="کتابخانهٔ دیتاست" data-ws-pane="datasets" data-ws-datasets hidden>'
        .'<header class="ws-library-head"><h2 class="ws-library-title" id="ws-datasets-title">کتابخانهٔ دیتاست</h2></header>'
        .'<div class="ws-dataset-searchrow"><form data-hf-search class="ws-dataset-search" role="search"><label class="ws-visually-hidden" for="ws-dataset-query">جست‌وجوی دیتاست</label><span class="ws-dataset-field"><input id="ws-dataset-query" data-hf-query type="search" minlength="2" maxlength="80" required placeholder="نام یا موضوع دیتاست؛ مثلاً iris یا sales" dir="auto" autocomplete="off" aria-label="جست‌وجوی دیتاست"><button type="button" class="ws-dataset-clear" data-hf-clear hidden aria-label="پاک‌کردن جست‌وجو" title="پاک‌کردن جست‌وجو">'.panel_icon('close',14).'</button></span><button class="btn btn-primary ws-dataset-search__submit" type="submit">جست‌وجوی دیتاست</button></form><a class="ws-dataset-guide" href="'.h('/dashboard/help/workspace-datasets?project='.(int)$id).'">شرایط و سهمیهٔ استفاده</a></div>'
        .'<div class="ws-library-body"><p role="status" aria-live="polite" data-hf-message>نام یا موضوع دیتاست را جست‌وجو کن؛ قبل از دریافت می‌توانی فایل‌ها و مجوز را بررسی کنی.</p><div data-hf-results class="ws-dataset-results"></div><div class="ws-dataset-more"><button type="button" class="ws-tool" data-hf-more hidden>نتایج بیشتر</button></div><section data-hf-detail hidden aria-label="جزئیات دیتاست"></section><div class="ws-section-heading"><h3>داده‌های این پروژه</h3><button class="btn btn-outline" type="button" data-hf-refresh>به‌روزرسانی وضعیت</button></div><div data-hf-imports class="ws-dataset-imports"></div></div></div>';
    // Charts and Images are galleries over the project's own files, not a
    // second store: outputs/charts/ holds saved charts and inputs/images/ or
    // outputs/images/ hold pictures. The folder is the contract, so a PNG in a
    // data folder is never presented as a chart. Both read the same manifest
    // the explorer shows, and every action (preview, download, delete) goes to
    // the server through the paths the workspace already uses.
    echo '<div class="ws-pane ws-pane--gallery" id="ws-pane-charts" role="tabpanel" aria-labelledby="ws-tab-charts" data-ws-pane="charts" hidden><div class="ws-gallery" data-ws-gallery="charts"><header class="ws-gallery__head"><div class="ws-gallery__title"><h2>نمودارهای پروژه</h2><p>هر فایلی که در <code dir="ltr">outputs/charts/</code> ذخیره شود اینجا فهرست می‌شود. نمودار بازمانده از هر اجرا خودکار در همین پوشه ذخیره می‌شود.</p></div><div class="ws-gallery__tools"><p class="ws-gallery__status" role="status" aria-live="polite" data-ws-gallery-status="charts"></p><button type="button" class="ws-tool" data-ws-gallery-refresh="charts">به‌روزرسانی</button></div></header><div class="ws-gallery__grid" data-ws-gallery-grid="charts"></div><div class="ws-gallery__empty" data-ws-gallery-empty="charts" hidden><span class="ws-gallery__empty-icon" aria-hidden="true">'.panel_icon('chart',26).'</span><h3>هنوز نموداری ذخیره نشده است</h3><p>با <code dir="ltr">plt.savefig("outputs/charts/chart.png")</code> نمودار را ذخیره کن، یا یک نمودار باز را در اجرا نگه دار تا خودکار همان‌جا ذخیره شود.</p></div></div></div>';
    echo '</div></section>';

    // Project settings. Everything shown here is read from the project's own
    // rows and the account's entitlements: the identity, the plan's real
    // ceilings, the storage the account actually uses, and the runtime the
    // server really has. The only action is the destructive one, which keeps
    // its own section and a real confirmation dialog naming the project.
    $settingsNotebook=$definition ? lp_notebook_path($definition) : '';
    $settingsEntry=trim((string)($row['entrypoint'] ?? 'main.py')) ?: 'main.py';
    $settingsDate=static function(string $utc): string {
        if ($utc==='') return '—';
        return function_exists('jdate') ? jdate($utc) : gmdate('Y-m-d',strtotime($utc.' UTC') ?: time());
    };
    $settingsCreated=$settingsDate((string)($row['project_created_at'] ?? ''));
    $settingsUpdated=$settingsDate((string)($row['updated_at'] ?? ''));
    echo '<dialog class="ws-project-dialog" data-ws-project-dialog aria-labelledby="ws-project-dialog-title"><div class="ws-project-dialog__form">'
        .'<header class="ws-project-dialog__head"><div><span class="ws-micro-label">Project settings</span><h2 id="ws-project-dialog-title">'.h($name).'</h2></div><button type="button" class="ws-icon-btn" data-ws-project-dialog-close aria-label="بستن تنظیمات پروژه">✕</button></header>'
        .'<section class="ws-settings-block" aria-labelledby="ws-settings-general"><h3 id="ws-settings-general">اطلاعات پروژه</h3><dl class="ws-project-dialog__facts">'
        .'<div><dt>نام پروژه</dt><dd>'.h($name).'</dd></div>'
        .'<div><dt>شناسهٔ پروژه</dt><dd class="ws-fact-copy"><code dir="ltr" data-ws-project-id>#'.(int)$id.'</code><button type="button" class="ws-copy-btn" data-ws-copy-project-id aria-label="کپی شناسهٔ پروژه" title="کپی شناسهٔ پروژه">کپی</button></dd></div>'
        .'<div><dt>نوع پروژه</dt><dd>'.($settingsNotebook!=='' ? 'نوتبوک پایتون' : 'پروژهٔ پایتون').'</dd></div>'
        .'<div><dt>فایل اجرا</dt><dd dir="ltr">'.h($settingsEntry).'</dd></div>'
        .'<div><dt>تاریخ ایجاد</dt><dd>'.h($settingsCreated).'</dd></div>'
        .'<div><dt>آخرین ویرایش</dt><dd>'.h($settingsUpdated).'</dd></div>'
        .'</dl></section>'
        .'<section class="ws-settings-block" aria-labelledby="ws-settings-plan"><h3 id="ws-settings-plan">پلن و سهمیه</h3><dl class="ws-project-dialog__facts">'
        .'<div><dt>پلن</dt><dd data-ws-project-plan>'.h(entitlement_effective_plan($u)).'</dd></div>'
        .'<div><dt>وضعیت اشتراک</dt><dd data-ws-project-state>—</dd></div>'
        .'<div><dt>فضای مصرف‌شده</dt><dd data-ws-project-storage>—</dd></div>'
        .'<div><dt>پروژه‌های فعال</dt><dd data-ws-project-projects>—</dd></div>'
        .'<div><dt>سقف هر فایل</dt><dd data-ws-project-filelimit>—</dd></div>'
        .'</dl><p class="ws-project-dialog__note">این اعداد فقط خواندنی‌اند و از سرور خوانده می‌شوند؛ تغییر پلن از صفحهٔ پلن‌ها انجام می‌شود.</p></section>'
        .'<section class="ws-settings-block" aria-labelledby="ws-settings-env"><h3 id="ws-settings-env">محیط اجرا</h3><dl class="ws-project-dialog__facts">'
        .'<div><dt>سرویس اجرا</dt><dd data-ws-project-runner>—</dd></div>'
        .'<div><dt>نسخهٔ پایتون</dt><dd dir="ltr" data-ws-project-python>—</dd></div>'
        .($settingsNotebook!=='' ? '<div><dt>وضعیت کرنل</dt><dd data-ws-project-kernel>—</dd></div>' : '')
        .'</dl></section>'
        .'<p class="ws-project-dialog__note">ذخیره، اجرا و تاریخچه از همین محیط انجام می‌شود؛ این بخش فقط اطلاعات و مدیریت پروژه است.</p>'
        .'<section class="ws-project-dialog__danger" data-ws-danger aria-labelledby="ws-danger-title"><h3 id="ws-danger-title">حذف پروژه</h3><p>حذف به سطل بازیافت منتقل می‌کند؛ بازیابی از فهرست پروژه‌ها ممکن است. حذف دائمی هم از همان فهرست، روی پروژه‌های سطل بازیافت انجام می‌شود.</p><button type="button" class="ws-tool ws-tool--danger" data-ws-action="delete" disabled>انتقال پروژه به سطل بازیافت</button></section>'
        .'</div></dialog>';
    echo '<dialog class="ws-project-dialog ws-project-dialog--confirm" data-ws-delete-dialog aria-labelledby="ws-delete-title"><form method="dialog" class="ws-project-dialog__form"><h2 id="ws-delete-title">انتقال «'.h($name).'» به سطل بازیافت؟</h2><p class="ws-project-dialog__note">این پروژه از میزکار خارج می‌شود. بازیابی از فهرست پروژه‌ها ممکن است و نسخه‌ها و کامیت‌های ثبت‌شده پاک نمی‌شوند.</p><p class="ws-delete-result" data-ws-delete-result role="status" aria-live="assertive" hidden></p><div class="ws-project-dialog__actions"><button type="submit" value="cancel" class="ws-tool" data-ws-delete-cancel>انصراف</button><button type="button" class="ws-tool ws-tool--danger" data-ws-delete-confirm>انتقال به سطل بازیافت</button></div></form></dialog>';

    // Challenge evaluation. The dialog is the readable form of the server's own
    // checks: the criteria are the challenge's, in the catalogue's order, and
    // each one is revealed with the verdict the server returned for it.
    echo '<dialog class="ws-project-dialog ws-eval-dialog" data-ws-eval-dialog aria-labelledby="ws-eval-title"><div class="ws-project-dialog__form ws-eval"><header class="ws-eval__head"><div class="ws-eval__heading"><span class="ws-micro-label">Challenge evaluation</span><h2 id="ws-eval-title">ارزیابی چالش</h2><p class="ws-eval__lead" data-ws-eval-lead>معیارهای این چالش یکی‌یکی اجرا می‌شوند و نتیجهٔ هرکدام از سرور خوانده می‌شود.</p></div><button type="button" class="ws-icon-btn" data-ws-eval-close aria-label="بستن ارزیابی">✕</button></header><ol class="ws-stepper" data-ws-eval-criteria></ol><div class="ws-eval__result" data-ws-eval-result hidden><p class="ws-eval__verdict" data-ws-eval-verdict role="status" aria-live="polite"></p><p class="ws-eval__xp" data-ws-eval-xp></p></div><div class="ws-eval__actions"><button type="button" class="ws-tool ws-tool--primary" data-ws-eval-claim hidden>دریافت XP</button><button type="button" class="ws-tool" data-ws-eval-back hidden>بازگشت به فضای کدنویسی</button></div></div></dialog>';

    // Toasts: short-lived confirmations that never cover a control. The live
    // status line above stays for screen readers and for a log of the last event.
    echo '<div class="ws-toasts" data-ws-toasts role="region" aria-label="پیام‌های سیستم" aria-live="polite"></div>';

    echo '<nav class="ws-mobilebar" aria-label="جابه‌جایی بین پنل‌ها"><button type="button" data-ws-mobile-view="explorer" aria-pressed="false"><span class="ws-icon" aria-hidden="true">'.panel_icon('files',20).'</span><span class="ws-mobilebar__label">فایل‌ها</span></button><button type="button" data-ws-mobile-view="editor" aria-pressed="true"><span class="ws-icon" aria-hidden="true">'.panel_icon('pencil',20).'</span><span class="ws-mobilebar__label">ویرایشگر</span></button><button type="button" data-ws-mobile-view="bottom" aria-pressed="false"><span class="ws-icon" aria-hidden="true">'.panel_icon('panel',20).'</span><span class="ws-mobilebar__label">پنل پایین</span></button></nav>';
    echo '<noscript><p class="ws-noscript">ویرایشگر پایتون برای ذخیره، اجرا و مدیریت فایل به JavaScript نیاز دارد.</p></noscript>';
    // Commit is an explicit action of its own; the dialog only collects the
    // message. Validation, ownership and the plan are decided on the server.
    echo '<dialog class="ws-restore-dialog ws-commit-dialog" data-ws-commit-dialog aria-labelledby="ws-commit-title"><form method="dialog"><h2 id="ws-commit-title">ثبت کامیت از وضعیت فعلی</h2><p class="ws-restore-snapshot">وضعیت فعلی پروژه به‌صورت یک Snapshot تغییرناپذیر ثبت می‌شود. ذخیره‌های معمول کامیت نمی‌سازند.</p><label class="ws-commit-field"><span>پیام کامیت</span><textarea data-ws-commit-message rows="3" maxlength="200" required placeholder="مثلاً پیاده‌سازی تابع فاصله"></textarea></label><p class="ws-restore-result" role="status" aria-live="assertive" data-ws-commit-result hidden></p><div class="ws-restore-actions"><button type="submit" value="cancel" class="ws-tool" data-ws-commit-cancel>انصراف</button><button type="button" class="ws-restore-confirm" data-ws-commit-confirm>ثبت کامیت</button></div></form></dialog>';
    // A single confirmation dialog replaces the browser's own confirm box, so a
    // destructive action states what it will do in the page's own language.
    echo '<dialog class="ws-project-dialog ws-project-dialog--confirm" data-ws-confirm-dialog aria-labelledby="ws-confirm-title"><form method="dialog" class="ws-project-dialog__form"><h2 id="ws-confirm-title" data-ws-confirm-title>تأیید عملیات</h2><p class="ws-project-dialog__note" data-ws-confirm-body></p><div class="ws-project-dialog__actions"><button type="submit" value="cancel" class="ws-tool" data-ws-confirm-cancel>انصراف</button><button type="button" class="ws-tool ws-tool--danger" data-ws-confirm-ok>تأیید</button></div></form></dialog>';
    // Plot preview: the output pane shows the image inline; this dialog opens
    // the same blob at full size with its download link.
    echo '<dialog class="ws-project-dialog ws-plot-dialog" data-ws-plot-dialog aria-labelledby="ws-plot-title"><div class="ws-project-dialog__form"><header class="ws-project-dialog__head"><h2 id="ws-plot-title" data-ws-plot-title>پیش‌نمایش نمودار</h2><button type="button" class="ws-icon-btn" data-ws-plot-close aria-label="بستن پیش‌نمایش">✕</button></header><div class="ws-plot-dialog__canvas"><img data-ws-plot-image alt="نمودار خروجی در اندازهٔ بزرگ"></div><p class="ws-project-dialog__note">برای دریافت فایل اصلی از لینک دانلود استفاده کن؛ تصویر همین خروجی اجراست.</p><div class="ws-project-dialog__actions"><a class="ws-tool" data-ws-plot-download download>دانلود PNG</a><button type="button" class="ws-tool" data-ws-plot-close>بستن</button></div></div></dialog>';
    // One menu serves the explorer, the tabs and the activity bar's overflow.
    // It is rendered once and positioned where it is opened.
    echo '<div class="ws-menu" data-ws-menu role="menu" aria-label="عملیات" hidden></div>';
    echo '</main>';
}
function ws_lesson_exercises(int $userId,int $lessonId): void {
    $templates=q("SELECT id,title,instructions,course_id,lesson_id,status FROM workspace_templates WHERE lesson_id=? AND status='published' LIMIT 100",[$lessonId])->fetchAll();
    if (!$templates) return;
    ws_assets(); echo '<section class="panel-card"><h2>تمرین‌های کدنویسی این درس</h2><p data-ws-message role="status"></p>';
    foreach ($templates as $template) {
        if (!ws_template_allowed($template,$userId)) continue;
        ws_form('create'); echo '<input type="hidden" name="template_id" value="'.(int)$template['id'].'"><p>'.h($template['title']).'</p><button class="btn btn-primary">شروع یا ادامه تمرین</button></form>';
    }
    echo '</section>';
}
function ws_admin(): void {
    ws_assets(); $id=(int)($_GET['edit'] ?? 0); $template=$id?q('SELECT * FROM workspace_templates WHERE id=?',[$id])->fetch():false;
    echo '<main class="panel-content"><h1>مدیریت تمرین‌های پایتون</h1><p>این محتوا در میزکار مشترک باز می‌شود. به‌روزرسانی الگو فایل‌های کاربران را بازنویسی نمی‌کند. فایل‌های هم‌نام بارگذاری‌شده جایگزین نسخه الگو می‌شوند.</p><p role="status" data-ws-message></p><section class="panel-card">';
    ws_form('admin-template-save');
    echo '<input type="hidden" name="id" value="'.(int)($template['id'] ?? 0).'"><input type="hidden" name="revision" value="'.(int)($template['revision'] ?? 0).'"><label>عنوان<input name="title" required maxlength="180" value="'.h($template['title'] ?? '').'"></label><label>توضیحات و دستورالعمل<textarea name="instructions" maxlength="20000">'.h($template['instructions'] ?? '').'</textarea></label><label>وضعیت<select name="status"><option value="draft">پیش‌نویس</option><option value="published"'.(($template['status'] ?? '')==='published'?' selected':'').'>منتشرشده</option></select></label><label>دوره مرتبط<select name="course_id"><option value="">بدون دوره</option>';
    foreach (q('SELECT id,title FROM courses ORDER BY id')->fetchAll() as $course) echo '<option value="'.(int)$course['id'].'"'.((int)($template['course_id'] ?? 0)===(int)$course['id']?' selected':'').'>'.h($course['title']).'</option>';
    echo '</select></label><label>درس مرتبط<select name="lesson_id"><option value="">بدون درس</option>';
    foreach (q('SELECT id,title,course_id FROM lessons ORDER BY course_id,position')->fetchAll() as $lesson) echo '<option value="'.(int)$lesson['id'].'"'.((int)($template['lesson_id'] ?? 0)===(int)$lesson['id']?' selected':'').'>'.h($lesson['title']).' — Course '.(int)$lesson['course_id'].'</option>';
    echo '</select></label><label>پروژه کاتالوگ<select name="catalog_index"><option value="">تمرین مستقل</option>';
    foreach (PROJECTS as $i=>$project) echo '<option value="'.$i.'"'.($template && $template['catalog_index']!==null && (int)$template['catalog_index']===$i?' selected':'').'>'.h($project['title']).'</option>';
    echo '</select></label><label>وابستگی‌های مجاز requirements.txt<textarea name="requirements" dir="ltr" placeholder="numpy==2.2.3"></textarea></label><p>نصب اینترنتی در زمان اجرا مجاز نیست. فقط نسخه‌های ازپیش‌تأییدشدهٔ تصویر اجرایی پشتیبانی می‌شوند.</p><label>فایل‌های اولیه و دیتاست<input type="file" name="files[]" multiple></label><label>ZIP مجموعه فایل‌ها<input type="file" name="archive" accept=".zip"></label><button class="btn btn-primary">ذخیره تمرین</button></form></section><section class="panel-list">';
    foreach (q('SELECT id,title,status,revision,bytes FROM workspace_templates ORDER BY id DESC')->fetchAll() as $row) { echo '<article class="panel-card"><h2>'.h($row['title']).'</h2><p>'.h($row['status']).' · نسخه '.fa($row['revision']).' · '.fa($row['bytes']).' بایت</p>'; linkto('dashboard/workspace-templates?edit='.$row['id'],'ویرایش تمرین ←','btn btn-outline'); echo '</article>'; }
    echo '</section></main>';
}
