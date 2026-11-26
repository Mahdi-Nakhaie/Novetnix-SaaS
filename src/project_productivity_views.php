<?php
declare(strict_types=1);

// The per-project organisation screen: categories and tags (Pro), sticky notes
// and tasks (everyone). It is a separate page from the editor on purpose — the
// editor owns files and execution, and nothing here touches them.
//
// Every form is a real form that posts to the server and is answered with a
// redirect. productivity.js only upgrades those forms in place (autosave,
// inline status changes), so the features work with no script at all.

require_once __DIR__.'/project_productivity.php';

function pp_upgrade_panel(string $title,string $lead): void {
    // A locked panel, not a broken control: the copy says what Pro adds, the
    // chain marks it as gated, and the call to action carries its own loading
    // state while the plan page opens.
    echo '<div class="pp-lock" data-pp-lock><span class="pp-lock__mark" aria-hidden="true">'.panel_icon('lock',22).'</span>';
    echo '<div class="pp-lock__copy"><span class="pp-lock__plan">'.panel_icon('chain',13).' ویژهٔ پلن پرو</span><h3>'.h($title).'</h3><p>'.h($lead).'</p></div>';
    echo '<a class="pp-btn pp-btn--primary pp-upgrade" href="'.h(url('courses#plans')).'" data-pp-upgrade><span data-pp-upgrade-label>ارتقا به پلن پرو</span></a></div>';
}

function pp_tag_chip(array $tag,string $extraClass=''): void {
    $color=in_array((string)$tag['color'],PP_TAG_COLORS,true) && $tag['color']!=='' ? ' pp-tag--'.$tag['color'] : '';
    echo '<span class="pp-tag'.$color.($extraClass!==''?' '.$extraClass:'').'">'.h($tag['name']).'</span>';
}

function pp_organize_section(array $u,array $project,array $rules): void {
    $userId=(int)$u['id']; $projectId=(int)$project['project_id'];
    $categories=$rules['paid'] ? project_category_list($userId) : [];
    $tags=$rules['paid'] ? pp_tag_list($userId) : [];
    $attached=pp_project_tags($userId,$projectId);
    $attachedIds=array_map(static fn(array $t): int=>(int)$t['id'],$attached);
    $current=$project['category_id']===null ? '' : (string)(int)$project['category_id'];

    echo '<section class="pp-card pp-organize" aria-labelledby="pp-organize-title"><header class="pp-card__head"><span class="pp-card__icon" aria-hidden="true">'.panel_icon('tag',18).'</span><div><h2 id="pp-organize-title">دسته و برچسب‌ها</h2><p>برای پیدا کردن سریع پروژه بین کارهای دیگر.</p></div></header>';
    if (!$rules['paid']) {
        pp_upgrade_panel('دسته‌بندی و برچسب‌گذاری در پلن پرو','با پلن پرو پروژه‌ها را دسته‌بندی کن و برچسب بزن تا فهرست میزکارها با فیلتر دسته و برچسب باریک شود. یادداشت‌ها، کارها و فایل‌ها در پلن رایگان بدون محدودیت کار می‌کنند.');
        echo '</section>';
        return;
    }
    // -- Category
    echo '<div class="pp-field"><span class="pp-field__label">دسته‌بندی</span>';
    if ($categories) {
        echo '<form class="pp-inline-form" action="'.h(url('workspace/category/assign')).'" method="post" data-pp-form><input type="hidden" name="csrf" value="'.h(csrf()).'"><input type="hidden" name="project_id" value="'.$projectId.'"><label class="pp-select"><span class="sr-only">دسته‌بندی پروژه</span><select name="category_id">';
        echo '<option value="">بدون دسته‌بندی</option>';
        foreach ($categories as $category) echo '<option value="'.(int)$category['id'].'"'.($current===(string)(int)$category['id']?' selected':'').'>'.h($category['name']).'</option>';
        echo '</select></label><button class="pp-btn pp-btn--ghost">ذخیره</button></form>';
    } else {
        echo '<p class="pp-hint">هنوز دسته‌بندی نساخته‌ای. از صفحهٔ پروژه‌ها یک دسته بساز و همین‌جا انتخابش کن.</p>';
    }
    echo '</div>';
    // -- Tags attached
    echo '<div class="pp-field"><span class="pp-field__label">برچسب‌های این پروژه</span>';
    if ($attached) {
        echo '<ul class="pp-tags" data-pp-attached>';
        foreach ($attached as $tag) {
            echo '<li>'; pp_tag_chip($tag);
            echo '<form action="'.h(url('workspace/tags')).'" method="post" data-pp-form class="pp-tag__remove"><input type="hidden" name="csrf" value="'.h(csrf()).'"><input type="hidden" name="action" value="detach"><input type="hidden" name="project_id" value="'.$projectId.'"><input type="hidden" name="tag_id" value="'.(int)$tag['id'].'"><button class="pp-chip-btn" aria-label="'.h('برداشتن برچسب '.$tag['name']).'">✕</button></form></li>';
        }
        echo '</ul>';
    } else {
        echo '<p class="pp-hint" data-pp-no-tags>هنوز برچسبی به این پروژه نزده‌ای.</p>';
    }
    echo '</div>';
    // -- Attach an existing tag
    if ($tags) {
        $free=array_values(array_filter($tags,static fn(array $t): bool=>!in_array((int)$t['id'],$attachedIds,true)));
        if ($free) {
            echo '<div class="pp-field"><span class="pp-field__label">افزودن برچسب</span><ul class="pp-tags">';
            foreach ($free as $tag) {
                echo '<li><form action="'.h(url('workspace/tags')).'" method="post" data-pp-form><input type="hidden" name="csrf" value="'.h(csrf()).'"><input type="hidden" name="action" value="attach"><input type="hidden" name="project_id" value="'.$projectId.'"><input type="hidden" name="tag_id" value="'.(int)$tag['id'].'"><button class="pp-tag pp-tag--add'.(in_array((string)$tag['color'],PP_TAG_COLORS,true) && $tag['color']!==''?' pp-tag--'.$tag['color']:'').'">'.h($tag['name']).' +</button></form></li>';
            }
            echo '</ul></div>';
        }
    }
    // -- Manage tags
    echo '<details class="pp-tags__manage"><summary>'.panel_icon('tag',15).' ساخت و مدیریت برچسب‌ها <span class="pp-count">'.fa(count($tags)).'</span></summary><div class="pp-tags__body">';
    echo '<form class="pp-tag-create" action="'.h(url('workspace/tags')).'" method="post" data-pp-form><input type="hidden" name="csrf" value="'.h(csrf()).'"><input type="hidden" name="action" value="create"><input type="hidden" name="project_id" value="'.$projectId.'"><label>برچسب تازه<input name="name" required maxlength="'.PP_TAG_NAME_CHARS.'" placeholder="مثلاً تحلیل داده" autocomplete="off"></label><button class="pp-btn pp-btn--primary">افزودن</button></form>';
    if ($tags) {
        echo '<ul class="pp-tags__list">';
        foreach ($tags as $tag) {
            echo '<li><form action="'.h(url('workspace/tags')).'" method="post" data-pp-form><input type="hidden" name="csrf" value="'.h(csrf()).'"><input type="hidden" name="action" value="delete"><input type="hidden" name="tag_id" value="'.(int)$tag['id'].'"><span class="pp-tag__name">'.h($tag['name']).' <small>'.fa((int)$tag['project_count']).' پروژه</small></span><button class="pp-chip-btn" data-confirm="'.h('برچسب «'.$tag['name'].'» حذف شود؟ از همهٔ پروژه‌ها برداشته می‌شود و پروژه‌ها حذف نمی‌شوند.').'" aria-label="'.h('حذف برچسب '.$tag['name']).'">'.panel_icon('trash',15).'</button></form></li>';
        }
        echo '</ul>';
    } else {
        echo '<p class="pp-hint">برچسب‌ها در همهٔ پروژه‌های فعال‌ات قابل استفاده‌اند؛ سقف هر حساب '.fa(PP_TAG_LIMIT).' برچسب است.</p>';
    }
    echo '</div></details></section>';
}

function pp_notes_section(array $u,array $project): void {
    $userId=(int)$u['id']; $projectId=(int)$project['project_id'];
    $notes=pp_notes($userId,$projectId);
    echo '<section class="pp-card pp-notes" aria-labelledby="pp-notes-title" data-pp-notes data-project="'.$projectId.'"><header class="pp-card__head"><span class="pp-card__icon" aria-hidden="true">'.panel_icon('note',18).'</span><div><h2 id="pp-notes-title">یادداشت‌ها</h2><p>فکرها، تصمیم‌ها و نکته‌های این پروژه؛ مستقل از کارها.</p></div><span class="pp-count" data-pp-note-count>'.fa(count($notes)).'</span></header>';
    echo '<p class="pp-status" role="status" aria-live="polite" data-pp-note-message></p>';

    echo '<form class="pp-note-create" action="'.h(url('workspace/notes')).'" method="post" data-pp-note-create><input type="hidden" name="csrf" value="'.h(csrf()).'"><input type="hidden" name="action" value="create"><input type="hidden" name="project_id" value="'.$projectId.'"><label class="pp-note-create__title">یادداشت تازه<input name="title" maxlength="'.PP_NOTE_TITLE_CHARS.'" placeholder="عنوان (اختیاری)" autocomplete="off"></label><label class="pp-note-create__body"><span class="sr-only">متن یادداشت</span><textarea name="body" rows="2" maxlength="'.PP_NOTE_BODY_CHARS.'" placeholder="چیزی بنویس و ذخیره کن…"></textarea></label><div class="pp-note-create__foot"><small>متن یا عنوان کافی است.</small><button class="pp-btn pp-btn--primary">افزودن یادداشت</button></div></form>';

    echo '<div class="pp-notes__empty"'.($notes?' hidden':'').' data-pp-notes-empty><span aria-hidden="true">'.panel_icon('note',26).'</span><strong>هنوز یادداشتی نداری</strong><p>یک نکته یا تصمیم پروژه را همین بالا بنویس؛ همان لحظه ذخیره می‌شود.</p></div>';

    echo '<ul class="pp-notes__list" data-pp-notes-list>';
    foreach ($notes as $note) pp_note_item($note);
    echo '</ul></section>';
}

function pp_note_item(array $note): void {
    $id=(int)$note['id'];
    echo '<li class="pp-note" id="note-'.$id.'" data-pp-note data-id="'.$id.'" data-revision="'.(int)$note['revision'].'">';
    echo '<form class="pp-note__form" action="'.h(url('workspace/notes')).'" method="post" data-pp-note-form><input type="hidden" name="csrf" value="'.h(csrf()).'"><input type="hidden" name="action" value="save"><input type="hidden" name="id" value="'.$id.'"><input type="hidden" name="project_id" value="'.(int)$note['project_id'].'"><input type="hidden" name="revision" value="'.(int)$note['revision'].'">';
    echo '<label class="pp-note__title"><span class="sr-only">عنوان یادداشت</span><input name="title" maxlength="'.PP_NOTE_TITLE_CHARS.'" value="'.h((string)$note['title']).'" placeholder="بدون عنوان" autocomplete="off"></label>';
    echo '<label class="pp-note__body"><span class="sr-only">متن یادداشت</span><textarea name="body" rows="4" maxlength="'.PP_NOTE_BODY_CHARS.'" placeholder="متن یادداشت">'.h((string)$note['body']).'</textarea></label>';
    echo '<div class="pp-note__foot"><span class="pp-save-state" data-pp-save-state data-state="idle">آخرین ویرایش: '.h(jdate((string)$note['updated_at'])).'</span><button class="pp-btn pp-btn--ghost pp-btn--sm">ذخیره</button></div></form>';
    echo '<form class="pp-note__delete" action="'.h(url('workspace/notes')).'" method="post" data-pp-form><input type="hidden" name="csrf" value="'.h(csrf()).'"><input type="hidden" name="action" value="delete"><input type="hidden" name="id" value="'.$id.'"><input type="hidden" name="project_id" value="'.(int)$note['project_id'].'"><input type="hidden" name="revision" value="'.(int)$note['revision'].'"><button class="pp-chip-btn" data-confirm="'.h('این یادداشت حذف شود؟ متن آن پاک می‌شود و بازگشتی ندارد.').'" aria-label="حذف یادداشت">'.panel_icon('trash',15).'</button></form>';
    echo '</li>';
}

function pp_task_labels(): array {
    return [
        'status' => ['open' => 'باز', 'in_progress' => 'در حال انجام', 'done' => 'انجام‌شده'],
        'priority' => ['high' => 'بالا', 'normal' => 'معمولی', 'low' => 'کم'],
    ];
}

function pp_due_label(array $task): string {
    return pp_task_due_label($task);
}

function pp_tasks_section(array $u,array $project): void {
    $userId=(int)$u['id']; $projectId=(int)$project['project_id'];
    $tasks=pp_tasks($userId,$projectId);
    $labels=pp_task_labels();
    $open=0; $done=0; $overdue=0;
    foreach ($tasks as $task) {
        if ($task['status']==='done') $done++; else $open++;
        if (pp_task_due_state($task)==='overdue') $overdue++;
    }
    echo '<section class="pp-card pp-tasks" aria-labelledby="pp-tasks-title" data-pp-tasks data-project="'.$projectId.'"><header class="pp-card__head"><span class="pp-card__icon" aria-hidden="true">'.panel_icon('check',18).'</span><div><h2 id="pp-tasks-title">کارهای پروژه</h2><p>آنچه باید انجام شود، با اولویت و مهلت.</p></div><span class="pp-count" data-pp-task-count>'.fa($open).' باز · '.fa($done).' انجام‌شده</span></header>';
    echo '<p class="pp-status" role="status" aria-live="polite" data-pp-task-message></p>';

    echo '<div class="pp-task-bar" role="group" aria-label="جست‌وجو و فیلتر کارها"><label class="pp-search"><span class="sr-only">جست‌وجوی کار</span>'.panel_icon('search',16).'<input type="search" placeholder="جست‌وجوی کار…" maxlength="80" autocomplete="off" data-pp-task-search></label>';
    echo '<label class="pp-select pp-select--sm"><span class="sr-only">وضعیت</span><select data-pp-task-filter="status"><option value="">همهٔ وضعیت‌ها</option><option value="open">باز</option><option value="in_progress">در حال انجام</option><option value="done">انجام‌شده</option><option value="overdue">با تأخیر</option></select></label>';
    echo '<label class="pp-select pp-select--sm"><span class="sr-only">اولویت</span><select data-pp-task-filter="priority"><option value="">همهٔ اولویت‌ها</option><option value="high">بالا</option><option value="normal">معمولی</option><option value="low">کم</option></select></label>';
    echo '<button type="button" class="pp-link-btn" data-pp-task-reset hidden>پاک‌کردن فیلترها</button></div>';

    echo '<details class="pp-task-create"'.($tasks?'':' open').'><summary>'.panel_icon('plus',15).' کار تازه</summary><form action="'.h(url('workspace/tasks')).'" method="post" data-pp-task-create><input type="hidden" name="csrf" value="'.h(csrf()).'"><input type="hidden" name="action" value="create"><input type="hidden" name="project_id" value="'.$projectId.'">';
    echo '<label class="pp-field-full">عنوان<input name="title" required maxlength="'.PP_TASK_TITLE_CHARS.'" placeholder="مثلاً پاک‌سازی داده‌های فروش" autocomplete="off"></label>';
    echo '<label class="pp-field-full">توضیح (اختیاری)<textarea name="description" rows="2" maxlength="'.PP_TASK_DESCRIPTION_CHARS.'"></textarea></label>';
    echo '<div class="pp-task-create__row"><label>اولویت<select name="priority"><option value="normal">معمولی</option><option value="high">بالا</option><option value="low">کم</option></select></label><label>مهلت<input type="date" name="due_at" dir="ltr"></label><label>وضعیت<select name="status"><option value="open">باز</option><option value="in_progress">در حال انجام</option></select></label><button class="pp-btn pp-btn--primary">افزودن</button></div></form></details>';

    echo '<div class="pp-tasks__empty"'.($tasks?' hidden':'').' data-pp-tasks-empty><span aria-hidden="true">'.panel_icon('check',26).'</span><strong>کاری ثبت نشده</strong><p>اولین کار را از «کار تازه» بالا اضافه کن؛ هر کار اولویت و مهلت خودش را دارد.</p></div>';
    echo '<ul class="pp-tasks__list" data-pp-tasks-list>';
    foreach ($tasks as $task) pp_task_item($task,$labels);
    echo '</ul>';
    echo '<div class="pp-tasks__none" data-pp-tasks-none hidden>کاری با این فیلتر پیدا نشد. جست‌وجو را کوتاه‌تر کن یا فیلتر را بردار.</div>';
    echo '</section>';
}

function pp_task_item(array $task,array $labels): void {
    $id=(int)$task['id'];
    $due=pp_task_due_state($task);
    $search=implode(' ',[(string)$task['title'],(string)$task['description']]);
    echo '<li class="pp-task'.($task['status']==='done'?' is-done':'').($due==='overdue'?' is-overdue':'').'" id="task-'.$id.'" data-pp-task data-id="'.$id.'" data-revision="'.(int)$task['revision'].'" data-status="'.h($task['status']).'" data-priority="'.h($task['priority']).'" data-due="'.($due==='overdue'?'overdue':'').'" data-search="'.h($search).'">';
    echo '<form class="pp-task__form" action="'.h(url('workspace/tasks')).'" method="post" data-pp-task-form><input type="hidden" name="csrf" value="'.h(csrf()).'"><input type="hidden" name="action" value="update"><input type="hidden" name="id" value="'.$id.'"><input type="hidden" name="project_id" value="'.(int)$task['project_id'].'"><input type="hidden" name="revision" value="'.(int)$task['revision'].'">';
    echo '<div class="pp-task__main"><label class="pp-task__check"><input type="checkbox" data-pp-task-done'.($task['status']==='done'?' checked':'').' aria-label="'.h('انجام‌شده: '.$task['title']).'"><span aria-hidden="true"></span></label><div class="pp-task__text"><label class="pp-task__title"><span class="sr-only">عنوان کار</span><input name="title" maxlength="'.PP_TASK_TITLE_CHARS.'" value="'.h((string)$task['title']).'" autocomplete="off"></label>';
    $meta=[];
    $dueLabel=pp_due_label($task);
    if ($dueLabel!=='') $meta[]='<span class="pp-task__due pp-task__due--'.$due.'">'.panel_icon('calendar',13).h($dueLabel).'</span>';
    $meta[]='<span class="pp-task__stamp">آخرین تغییر '.h(jdate((string)$task['updated_at'])).'</span>';
    echo '<div class="pp-task__meta">'.implode('',$meta).'</div></div>';
    echo '<div class="pp-task__controls"><label class="pp-select pp-select--xs"><span class="sr-only">وضعیت</span><select name="status">';
    foreach ($labels['status'] as $value=>$text) echo '<option value="'.$value.'"'.($task['status']===$value?' selected':'').'>'.$text.'</option>';
    echo '</select></label><label class="pp-select pp-select--xs"><span class="sr-only">اولویت</span><select name="priority">';
    foreach ($labels['priority'] as $value=>$text) echo '<option value="'.$value.'"'.($task['priority']===$value?' selected':'').'>'.$text.'</option>';
    echo '</select></label><label class="pp-date"><span class="sr-only">مهلت</span><input type="date" name="due_at" dir="ltr" value="'.h((string)($task['due_at'] ?? '')).'"></label><button class="pp-btn pp-btn--ghost pp-btn--sm">ذخیره</button></div></div>';
    echo '<details class="pp-task__more"><summary>توضیح و حذف</summary><label>توضیح<textarea name="description" rows="3" maxlength="'.PP_TASK_DESCRIPTION_CHARS.'">'.h((string)$task['description']).'</textarea></label><span class="pp-save-state" data-pp-save-state data-state="idle"></span></details></form>';
    echo '<form class="pp-task__delete" action="'.h(url('workspace/tasks')).'" method="post" data-pp-form><input type="hidden" name="csrf" value="'.h(csrf()).'"><input type="hidden" name="action" value="delete"><input type="hidden" name="id" value="'.$id.'"><input type="hidden" name="project_id" value="'.(int)$task['project_id'].'"><input type="hidden" name="revision" value="'.(int)$task['revision'].'"><button class="pp-chip-btn" data-confirm="'.h('کار «'.$task['title'].'» حذف شود؟ این کار بازگشتی ندارد.').'" aria-label="'.h('حذف کار '.$task['title']).'">'.panel_icon('trash',15).'</button></form>';
    echo '</li>';
}

function pp_project_page(array $u,array $project): void {
    $userId=(int)$u['id']; $projectId=(int)$project['project_id'];
    $rules=pp_organize_rules($u);
    $categories=project_category_list($userId);
    $categoryName='';
    if ($project['category_id']!==null) foreach ($categories as $category) if ((int)$category['id']===(int)$project['category_id']) $categoryName=(string)$category['name'];
    $tags=pp_project_tags($userId,$projectId);
    $notesCount=count(pp_notes($userId,$projectId));
    $taskRows=pp_tasks($userId,$projectId);

    echo '<script src="/assets/productivity.js?v=1" defer></script>';
    echo '<main class="panel-content pp-hub" data-pp-hub data-project="'.$projectId.'" data-csrf="'.h(csrf()).'">';
    echo '<a class="pp-back" href="'.h(url('dashboard/projects')).'">'.panel_icon('chevron',16).' بازگشت به پروژه‌ها</a>';

    echo '<header class="pp-head"><div class="pp-head__copy"><span class="pn-eyebrow">سازمان پروژه</span><h1>'.h((string)$project['title']).'</h1><ul class="pp-head__chips">';
    if ((int)$project['catalog_index']>=100) echo '<li class="pp-head__chip">'.panel_icon('badge',14).' پروژهٔ کاتالوگ '.fa((int)$project['catalog_index']-99).'</li>';
    else echo '<li class="pp-head__chip">'.panel_icon('folder',14).' میزکار آزاد</li>';
    if ($categoryName!=='') echo '<li class="pp-head__chip">'.panel_icon('folder',14).' '.h($categoryName).'</li>';
    if (!$rules['paid']) echo '<li class="pp-head__chip pp-head__chip--lock">'.panel_icon('chain',13).' دسته و برچسب: پلن پرو</li>';
    foreach ($tags as $tag) { echo '<li class="pp-head__tag">'; pp_tag_chip($tag); echo '</li>'; }
    echo '</ul><p class="pp-head__meta"><span>'.fa((int)$project['bytes']).' بایت فایل</span><span>نسخه '.fa((int)$project['revision']).'</span><span>آخرین تغییر '.h(jdate((string)$project['updated_at'])).'</span><span>'.fa($notesCount).' یادداشت</span><span>'.fa(count($taskRows)).' کار</span></p></div>';
    echo '<div class="pp-head__actions">'; linkto('dashboard/workspace/'.$projectId,'بازکردن میزکار','pp-btn pp-btn--primary'); linkto('dashboard/projects','فهرست پروژه‌ها','pp-btn pp-btn--ghost'); echo '</div></header>';

    echo '<div class="pp-cols">';
    pp_notes_section($u,$project);
    pp_organize_section($u,$project,$rules);
    echo '</div>';
    pp_tasks_section($u,$project);
    echo '</main>';
}
