<?php
declare(strict_types=1);

// The per-project organisation screen: categories and tags (Pro), sticky notes
// and tasks (everyone). It is a separate page from the editor on purpose — the
// editor owns files and execution, and nothing here touches them.
//
// Every form is a real form that posts to the server and is answered with a
// redirect, and every control ships in its native form first: a real <select>,
// a real <input type="date">, a real checkbox. productivity.js only upgrades
// those in place (autosave, an M3-style select and a Jalali date picker), so
// with no script at all the page still works exactly as the server rendered it.

require_once __DIR__.'/project_productivity.php';

/* ---- Small pieces shared by the three cards ----------------------------- */

// A select that looks like NOVENTIX with or without script. The native control
// stays in the form and keeps its value; the styled trigger is the same option
// list with arrows and a menu, and it is only revealed once the script can
// actually answer a click (body.pp-js).
function pp_select(string $id,string $label,string $name,array $options,string $current='',string $class='',string $attrs=''): string {
    $current=(string)$current;
    $text=array_key_exists($current,$options) ? (string)$options[$current] : (string)reset($options);
    $html='<div class="pp-select'.($class!==''?' '.$class:'').'" data-pp-select>';
    $html.='<label class="sr-only" id="'.h($id).'-label" for="'.h($id).'">'.h($label).'</label>';
    $html.='<select id="'.h($id).'"'.($name!==''?' name="'.h($name).'"':'').($attrs!==''?' '.$attrs:'').'>';
    foreach ($options as $value=>$optionText) {
        $html.='<option value="'.h((string)$value).'"'.((string)$value===$current?' selected':'').'>'.h((string)$optionText).'</option>';
    }
    $html.='</select>';
    $html.='<button type="button" class="pp-select__trigger" data-pp-select-trigger aria-haspopup="listbox" aria-expanded="false" aria-labelledby="'.h($id).'-label '.h($id).'-value">'
        .'<span class="pp-select__value" id="'.h($id).'-value" data-pp-select-value>'.h($text).'</span>'
        .'<span class="pp-select__caret" aria-hidden="true">'.panel_icon('chevron',20).'</span></button>';
    $html.='</div>';
    return $html;
}

// A deadline. The value that is submitted is the ISO date the server has always
// accepted; what a reader sees is the Jalali date with a calendar to change it.
function pp_date(string $id,string $label,string $name,?string $value): string {
    $value=(string)($value ?? '');
    $text=$value!=='' ? pp_date_label($value) : 'بدون مهلت';
    $html='<div class="pp-date'.($value===''?' is-empty':'').'" data-pp-date>';
    $html.='<label class="sr-only" id="'.h($id).'-label" for="'.h($id).'">'.h($label).'</label>';
    $html.='<input id="'.h($id).'" type="date" name="'.h($name).'" value="'.h($value).'" dir="ltr">';
    $html.='<button type="button" class="pp-date__trigger" data-pp-date-trigger aria-haspopup="dialog" aria-expanded="false" aria-labelledby="'.h($id).'-label '.h($id).'-value">'
        .'<span class="pp-date__icon" aria-hidden="true">'.panel_icon('calendar',20).'</span>'
        .'<span class="pp-date__value" id="'.h($id).'-value" data-pp-date-value>'.h($text).'</span></button>';
    $html.='</div>';
    return $html;
}

// A file size a reader can hold in their head, from the byte count the row
// already carries. Nothing is rounded away: small files stay in bytes.
function pp_bytes(int $bytes): string {
    if ($bytes < 1024) return fa($bytes).' بایت';
    if ($bytes < 1024*1024) return fa((int)round($bytes/1024)).' کیلوبایت';
    return fa((int)round($bytes/(1024*1024),1)).' مگابایت';
}

function pp_date_label(string $ymd): string {
    static $months=[1=>'فروردین',2=>'اردیبهشت',3=>'خرداد',4=>'تیر',5=>'مرداد',6=>'شهریور',7=>'مهر',8=>'آبان',9=>'آذر',10=>'دی',11=>'بهمن',12=>'اسفند'];
    if (!preg_match('~^(\d{4})-(\d{2})-(\d{2})$~',$ymd,$m)) return $ymd;
    [$jy,$jm,$jd]=jdate_parts($m[1].'-'.$m[2].'-'.$m[3].' 00:00:00');
    if ($jy===0) return $ymd;
    return fa($jd).' '.($months[$jm] ?? '').' '.fa($jy);
}

function pp_card_head(string $id,string $icon,string $title,string $lead,string $count=''): void {
    echo '<header class="pp-card__head"><span class="pp-card__icon" aria-hidden="true">'.panel_icon($icon,22).'</span>';
    echo '<div class="pp-card__headline"><h2 id="'.h($id).'">'.h($title).'</h2><p>'.h($lead).'</p></div>';
    if ($count!=='') echo $count;
    echo '</header>';
}

/* ---- The Pro lock ------------------------------------------------------- */

function pp_upgrade_panel(string $title,string $lead): void {
    // A locked panel, not a broken control: the copy says what Pro adds, the
    // chain marks it as gated, and the call to action carries its own loading
    // state while the plan page opens.
    echo '<div class="pp-lock" data-pp-lock><span class="pp-lock__mark" aria-hidden="true">'.panel_icon('lock',26).'</span>';
    echo '<div class="pp-lock__copy"><span class="pp-lock__plan">'.panel_icon('chain',14).' ویژهٔ پلن پرو</span><h3>'.h($title).'</h3><p>'.h($lead).'</p></div>';
    echo '<ul class="pp-lock__list">'
        .'<li>'.panel_icon('tick',18).' دسته‌بندی پروژه و انتخاب دسته از همین صفحه</li>'
        .'<li>'.panel_icon('tick',18).' برچسب برای هر پروژه و استفادهٔ دوبارهٔ آن در پروژه‌های دیگر</li>'
        .'<li>'.panel_icon('tick',18).' فیلتر فهرست میزکارها بر اساس دسته و برچسب</li>'
        .'</ul>';
    echo '<a class="pp-btn pp-btn--primary pp-upgrade" href="'.h(url('courses#plans')).'" data-pp-upgrade><span data-pp-upgrade-label>ارتقا به پلن پرو</span></a></div>';
}

/* ---- Categories and tags ------------------------------------------------ */

function pp_tag_chip(array $tag,string $extraClass=''): void {
    $color=in_array((string)$tag['color'],PP_TAG_COLORS,true) && $tag['color']!=='' ? ' pp-tag--'.$tag['color'] : '';
    echo '<span class="pp-tag'.$color.($extraClass!==''?' '.$extraClass:'').'">'.h($tag['name']).'</span>';
}

// The tags of one project as they appear at the foot of its information card.
// Printed by one function so a tag added without a reload and a tag that was
// there at load are the same markup.
function pp_meta_tags_block(array $tags): void {
    echo '<div class="pp-meta__tags" data-pp-meta-tags><div class="pp-meta__tagshead"><h3>'.panel_icon('tag',18).' برچسب‌ها</h3><span class="pp-count pp-count--round">'.fa(count($tags)).'</span></div>';
    if ($tags) {
        echo '<ul class="pp-meta__taglist">';
        foreach ($tags as $tag) { echo '<li class="pp-meta__tag">'; pp_tag_chip($tag); echo '</li>'; }
        echo '</ul>';
    } else {
        echo '<p class="pp-meta__tagsempty">هنوز برچسبی روی این پروژه ننشسته است؛ از بخش سازمان یکی اضافه کن.</p>';
    }
    echo '</div>';
}

function pp_organize_section(array $u,array $project,array $rules): void {
    $userId=(int)$u['id']; $projectId=(int)$project['project_id'];
    $categories=$rules['paid'] ? project_category_list($userId) : [];
    $tags=$rules['paid'] ? pp_tag_list($userId) : [];
    $attached=pp_project_tags($userId,$projectId);
    $attachedIds=array_map(static fn(array $t): int=>(int)$t['id'],$attached);
    $current=$project['category_id']===null ? '' : (string)(int)$project['category_id'];

    echo '<section class="pp-card pp-organize" aria-labelledby="pp-organize-title">';
    pp_card_head('pp-organize-title','tag','دسته و برچسب‌ها','برای پیدا کردن سریع پروژه بین کارهای دیگر.',$rules['paid'] ? '<span class="pp-count pp-count--round" title="تعداد برچسب‌ها">'.fa(count($tags)).'</span>' : '');
    if (!$rules['paid']) {
        pp_upgrade_panel('دسته‌بندی و برچسب‌گذاری در پلن پرو','با پلن پرو پروژه‌ها را دسته‌بندی کن و برچسب بزن تا فهرست میزکارها با فیلتر دسته و برچسب باریک شود. یادداشت‌ها، کارها و فایل‌ها در پلن رایگان بدون محدودیت کار می‌کنند.');
        echo '</section>';
        return;
    }

    // -- Category: one select and one save button, sized to their job. The
    //    small "دسته‌بندی" caption is gone; the field names itself.
    echo '<div class="pp-block pp-block--category">';
    if ($categories) {
        $options=[''=>'بدون دسته‌بندی'];
        foreach ($categories as $category) $options[(string)(int)$category['id']]=(string)$category['name'];
        echo '<form class="pp-inline-form" action="'.h(url('workspace/category/assign')).'" method="post" data-pp-form><input type="hidden" name="csrf" value="'.h(csrf()).'"><input type="hidden" name="project_id" value="'.$projectId.'">';
        echo pp_select('pp-cat','دسته‌بندی پروژه','category_id',$options,$current,'pp-select--wide');
        echo '<button class="pp-btn pp-btn--ghost pp-btn--sm">ذخیره</button></form>';
    } else {
        echo '<p class="pp-hint">هنوز دسته‌بندی نساخته‌ای. از صفحهٔ پروژه‌ها یک دسته بساز و همین‌جا انتخابش کن.</p>';
    }
    echo '</div>';

    // -- Tags attached to this project
    echo '<div class="pp-block"><div class="pp-block__head"><span class="pp-field__label">برچسب‌های این پروژه</span>'.($attached?'<span class="pp-count pp-count--round">'.fa(count($attached)).'</span>':'').'</div>';
    if ($attached) {
        echo '<ul class="pp-tags" data-pp-attached>';
        foreach ($attached as $tag) {
            echo '<li>'; pp_tag_chip($tag);
            echo '<form action="'.h(url('workspace/tags')).'" method="post" data-pp-form class="pp-tag__remove"><input type="hidden" name="csrf" value="'.h(csrf()).'"><input type="hidden" name="action" value="detach"><input type="hidden" name="project_id" value="'.$projectId.'"><input type="hidden" name="tag_id" value="'.(int)$tag['id'].'"><button class="pp-chip-btn pp-chip-btn--tag" aria-label="'.h('برداشتن برچسب '.$tag['name']).'">'.panel_icon('close',18).'</button></form></li>';
        }
        echo '</ul>';
    } else {
        echo '<p class="pp-hint" data-pp-no-tags>هنوز برچسبی به این پروژه نزده‌ای.</p>';
    }
    echo '</div>';

    // -- Attach a tag that already exists
    if ($tags) {
        $free=array_values(array_filter($tags,static fn(array $t): bool=>!in_array((int)$t['id'],$attachedIds,true)));
        if ($free) {
            echo '<div class="pp-block"><div class="pp-block__head"><span class="pp-field__label">افزودن برچسب</span></div><ul class="pp-tags pp-tags--add">';
            foreach ($free as $tag) {
                echo '<li><form action="'.h(url('workspace/tags')).'" method="post" data-pp-form><input type="hidden" name="csrf" value="'.h(csrf()).'"><input type="hidden" name="action" value="attach"><input type="hidden" name="project_id" value="'.$projectId.'"><input type="hidden" name="tag_id" value="'.(int)$tag['id'].'"><button class="pp-tag pp-tag--add'.(in_array((string)$tag['color'],PP_TAG_COLORS,true) && $tag['color']!==''?' pp-tag--'.$tag['color']:'').'">'.h($tag['name']).' <span aria-hidden="true">'.panel_icon('plus',18).'</span></button></form></li>';
            }
            echo '</ul></div>';
        }
    }

    // -- Every tag, always open: creating one, seeing the whole list and
    //    deleting one are the same job, and a collapsed panel hid two of them.
    echo '<div class="pp-tags__manage"><div class="pp-tags__mhead"><span aria-hidden="true">'.panel_icon('tag',18).'</span><span class="pp-tags__mtitle">ساخت و مدیریت برچسب‌ها</span><span class="pp-count pp-count--round">'.fa(count($tags)).'</span></div><div class="pp-tags__body">';
    echo '<form class="pp-tag-create" action="'.h(url('workspace/tags')).'" method="post" data-pp-form><input type="hidden" name="csrf" value="'.h(csrf()).'"><input type="hidden" name="action" value="create"><input type="hidden" name="project_id" value="'.$projectId.'"><label><span>برچسب تازه</span><input name="name" required maxlength="'.PP_TAG_NAME_CHARS.'" placeholder="مثلاً تحلیل داده" autocomplete="off"></label><button class="pp-btn pp-btn--primary pp-btn--sm">افزودن</button></form>';
    if ($tags) {
        echo '<ul class="pp-tags__list">';
        foreach ($tags as $tag) {
            echo '<li><form action="'.h(url('workspace/tags')).'" method="post" data-pp-form><input type="hidden" name="csrf" value="'.h(csrf()).'"><input type="hidden" name="action" value="delete"><input type="hidden" name="tag_id" value="'.(int)$tag['id'].'"><span class="pp-tag__name">'.h($tag['name']).' <small>'.fa((int)$tag['project_count']).' پروژه</small></span><button class="pp-chip-btn pp-chip-btn--tag" data-confirm="'.h('برچسب «'.$tag['name'].'» حذف شود؟ از همهٔ پروژه‌ها برداشته می‌شود و پروژه‌ها حذف نمی‌شوند.').'" aria-label="'.h('حذف برچسب '.$tag['name']).'">'.panel_icon('trash',22).'</button></form></li>';
        }
        echo '</ul>';
    } else {
        echo '<p class="pp-hint">برچسب‌ها در همهٔ پروژه‌های فعال‌ات قابل استفاده‌اند؛ سقف هر حساب '.fa(PP_TAG_LIMIT).' برچسب است.</p>';
    }
    echo '</div></div></section>';
}

/* ---- Sticky notes ------------------------------------------------------- */

// How many notes the rail on the hub shows before "all notes" takes over.
const PP_NOTES_RAIL = 7;

function pp_notes_section(array $u,array $project): void {
    $userId=(int)$u['id']; $projectId=(int)$project['project_id'];
    $notes=pp_notes($userId,$projectId);
    $rail=array_slice($notes,0,PP_NOTES_RAIL);
    $allHref=url('dashboard/projects/'.$projectId.'/notes');

    echo '<section class="pp-card pp-notes" aria-labelledby="pp-notes-title" data-pp-notes data-project="'.$projectId.'" data-pp-notes-total="'.count($notes).'">';
    pp_card_head('pp-notes-title','note','یادداشت‌ها','فکرها، تصمیم‌ها و نکته‌های این پروژه؛ مستقل از کارها.','<span class="pp-count" data-pp-note-count>'.fa(count($notes)).'</span>');
    echo '<p class="pp-status" role="status" aria-live="polite" data-pp-note-message></p>';

    // The box you write in. What you write never stacks up inside it: it lands
    // in the rail below, which is its own surface.
    echo '<form class="pp-note-create" action="'.h(url('workspace/notes')).'" method="post" data-pp-note-create><input type="hidden" name="csrf" value="'.h(csrf()).'"><input type="hidden" name="action" value="create"><input type="hidden" name="project_id" value="'.$projectId.'">'
        .'<div class="pp-note-create__fields">'
        .'<label class="pp-note-create__title"><span>عنوان</span><input name="title" maxlength="'.PP_NOTE_TITLE_CHARS.'" placeholder="عنوان (اختیاری)" autocomplete="off"></label>'
        .'<label class="pp-note-create__body"><span>متن</span><textarea name="body" rows="3" maxlength="'.PP_NOTE_BODY_CHARS.'" placeholder="چیزی بنویس و ذخیره کن…"></textarea></label>'
        .'</div>'
        .'<div class="pp-note-create__foot"><small>متن یا عنوان کافی است.</small><button class="pp-btn pp-btn--primary pp-btn--sm">افزودن یادداشت</button></div></form>';

    // The rail: a card of its own, scrolled sideways.
    echo '<div class="pp-notes__railcard">';
    echo '<div class="pp-notes__railhead"><h3 id="pp-notes-rail-title">یادداشت‌های این پروژه</h3>'
        .'<p>'.($notes ? 'برای دیدن بقیه، نوار را افقی بکش.' : 'هنوز چیزی این‌جا نیست.').'</p></div>';

    echo '<div class="pp-notes__empty"'.($notes?' hidden':'').' data-pp-notes-empty><span aria-hidden="true">'.panel_icon('note',28).'</span><strong>هنوز یادداشتی نداری</strong><p>یک نکته یا تصمیم پروژه را در کادر بالا بنویس؛ همان لحظه ذخیره می‌شود و همین‌جا می‌نشیند.</p></div>';

    echo '<ul class="pp-notes__rail" data-pp-notes-list aria-labelledby="pp-notes-rail-title">';
    foreach ($rail as $note) pp_note_item($note);
    echo '</ul>';

    echo '<footer class="pp-notes__foot">'
        .'<span class="pp-notes__tally" data-pp-notes-tally>'.pp_notes_tally(count($rail),count($notes)).'</span>'
        .'<a class="pp-btn pp-btn--ghost pp-btn--sm pp-notes__all" href="'.h($allHref).'">همهٔ یادداشت‌ها</a>'
        .'</footer>';
    echo '</div></section>';
}

// "۲ از ۹ یادداشت" while there are more than the rail holds, the total otherwise.
function pp_notes_tally(int $shown,int $total): string {
    if ($total === 0) return 'بدون یادداشت';
    if ($total > $shown) return fa($shown).' از '.fa($total).' یادداشت';
    return fa($total).' یادداشت';
}

function pp_note_item(array $note): void {
    $id=(int)$note['id'];
    echo '<li class="pp-note" id="note-'.$id.'" data-pp-note data-id="'.$id.'" data-revision="'.(int)$note['revision'].'">';
    echo '<div class="pp-note__top"><span class="pp-note__pin" aria-hidden="true"></span>';
    echo '<p class="pp-note__stamp">'.h(jdate((string)$note['updated_at'])).'</p>';
    echo '<form class="pp-note__delete" action="'.h(url('workspace/notes')).'" method="post" data-pp-form><input type="hidden" name="csrf" value="'.h(csrf()).'"><input type="hidden" name="action" value="delete"><input type="hidden" name="id" value="'.$id.'"><input type="hidden" name="project_id" value="'.(int)$note['project_id'].'"><input type="hidden" name="revision" value="'.(int)$note['revision'].'"><button class="pp-chip-btn" data-confirm="'.h('این یادداشت حذف شود؟ متن آن پاک می‌شود و بازگشتی ندارد.').'" aria-label="حذف یادداشت">'.panel_icon('trash',24).'</button></form></div>';
    echo '<form class="pp-note__form" action="'.h(url('workspace/notes')).'" method="post" data-pp-note-form><input type="hidden" name="csrf" value="'.h(csrf()).'"><input type="hidden" name="action" value="save"><input type="hidden" name="id" value="'.$id.'"><input type="hidden" name="project_id" value="'.(int)$note['project_id'].'"><input type="hidden" name="revision" value="'.(int)$note['revision'].'">';
    echo '<label class="pp-note__title"><span class="sr-only">عنوان یادداشت</span><input name="title" maxlength="'.PP_NOTE_TITLE_CHARS.'" value="'.h((string)$note['title']).'" placeholder="بدون عنوان" autocomplete="off"></label>';
    echo '<label class="pp-note__body"><span class="sr-only">متن یادداشت</span><textarea name="body" rows="3" maxlength="'.PP_NOTE_BODY_CHARS.'" placeholder="متن یادداشت">'.h((string)$note['body']).'</textarea></label>';
    echo '<div class="pp-note__foot"><span class="pp-save-state" data-pp-save-state data-state="idle">ذخیرهٔ خودکار روشن</span><button class="pp-btn pp-btn--ghost pp-btn--sm">ذخیره</button></div></form>';
    echo '</li>';
}

/* ---- Tasks -------------------------------------------------------------- */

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
    $open=0; $done=0;
    foreach ($tasks as $task) { if ($task['status']==='done') $done++; else $open++; }

    echo '<section class="pp-card pp-tasks" aria-labelledby="pp-tasks-title" data-pp-tasks data-project="'.$projectId.'">';
    pp_card_head('pp-tasks-title','check','کارهای پروژه','آنچه باید انجام شود، با اولویت و مهلت.','<span class="pp-count" data-pp-task-count>'.fa($open).' باز · '.fa($done).' انجام‌شده</span>');
    echo '<p class="pp-status" role="status" aria-live="polite" data-pp-task-message></p>';

    // One search component: a single field, one icon, one clear control. The
    // wrapper is the field's only surface — nothing is nested inside it.
    echo '<div class="pp-task-bar" role="group" aria-label="جست‌وجو و فیلتر کارها">'
        .'<div class="pp-search" role="search">'
        .'<span class="pp-search__icon" aria-hidden="true">'.panel_icon('search',20).'</span>'
        .'<label class="sr-only" for="pp-task-search">جست‌وجوی کار</label>'
        .'<input id="pp-task-search" type="search" placeholder="جست‌وجوی کار…" maxlength="80" autocomplete="off" data-pp-task-search>'
        .'<button type="button" class="pp-search__clear" data-pp-task-clear hidden aria-label="پاک‌کردن جست‌وجو">'.panel_icon('close',20).'</button>'
        .'</div>';
    echo pp_select('pp-filter-status','فیلتر وضعیت','',[''=>'همهٔ وضعیت‌ها','open'=>'باز','in_progress'=>'در حال انجام','done'=>'انجام‌شده','overdue'=>'با تأخیر'],'','pp-select--sm','data-pp-task-filter="status"');
    echo pp_select('pp-filter-priority','فیلتر اولویت','',[''=>'همهٔ اولویت‌ها','high'=>'بالا','normal'=>'معمولی','low'=>'کم'],'','pp-select--sm','data-pp-task-filter="priority"');
    echo '<button type="button" class="pp-link-btn" data-pp-task-reset hidden>پاک‌کردن فیلترها</button></div>';

    // A new task is a deliberate step, not a permanent band across the card:
    // the summary is a real button, the form only exists while it is open.
    echo '<details class="pp-task-create"'.($tasks?'':' open').'><summary><span class="pp-task-create__mark" aria-hidden="true">'.panel_icon('plus',20).'</span>کار تازه<span class="pp-task-create__hint">عنوان، اولویت و مهلت</span></summary><form action="'.h(url('workspace/tasks')).'" method="post" data-pp-task-create><input type="hidden" name="csrf" value="'.h(csrf()).'"><input type="hidden" name="action" value="create"><input type="hidden" name="project_id" value="'.$projectId.'">';
    echo '<div class="pp-form-grid">'
        .'<label class="pp-form-field pp-form-field--wide"><span class="pp-field__label">عنوان</span><input name="title" required maxlength="'.PP_TASK_TITLE_CHARS.'" placeholder="مثلاً پاک‌سازی داده‌های فروش" autocomplete="off"></label>'
        .'<label class="pp-form-field pp-form-field--wide"><span class="pp-field__label">توضیح <small>اختیاری</small></span><textarea name="description" rows="2" maxlength="'.PP_TASK_DESCRIPTION_CHARS.'"></textarea></label>'
        .'</div>';
    echo '<div class="pp-form-grid pp-form-grid--controls">'
        .'<div class="pp-form-field"><span class="pp-field__label">اولویت</span>'.pp_select('pp-create-priority','اولویت','priority',['normal'=>'معمولی','high'=>'بالا','low'=>'کم'],'normal').'</div>'
        .'<div class="pp-form-field"><span class="pp-field__label">مهلت</span>'.pp_date('pp-create-due','مهلت','due_at',null).'</div>'
        .'<div class="pp-form-field"><span class="pp-field__label">وضعیت</span>'.pp_select('pp-create-status','وضعیت','status',['open'=>'باز','in_progress'=>'در حال انجام'],'open').'</div>'
        .'<div class="pp-form-actions"><button class="pp-btn pp-btn--primary">افزودن کار</button></div>'
        .'</div></form></details>';

    echo '<div class="pp-tasks__empty"'.($tasks?' hidden':'').' data-pp-tasks-empty><span aria-hidden="true">'.panel_icon('check',24).'</span><strong>کاری ثبت نشده</strong><p>اولین کار را از «کار تازه» بالا اضافه کن؛ هر کار اولویت و مهلت خودش را دارد.</p></div>';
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
    $status=(string)$task['status'];
    $priority=(string)$task['priority'];
    $statusClass=str_replace('_','-',$status);
    $dueLabel=pp_due_label($task);
    $description=trim((string)$task['description']);

    echo '<li class="pp-task'.($status==='done'?' is-done':'').($due==='overdue'?' is-overdue':'').'" id="task-'.$id.'" data-pp-task data-id="'.$id.'" data-revision="'.(int)$task['revision'].'" data-status="'.h($status).'" data-priority="'.h($priority).'" data-due="'.($due==='overdue'?'overdue':'').'" data-search="'.h($search).'">';

    // -- View mode: everything needed to triage the task, and nothing to type in
    echo '<div class="pp-task__row">';
    echo '<label class="pp-task__check"><input type="checkbox" data-pp-task-done'.($status==='done'?' checked':'').' aria-label="'.h('انجام‌شده: '.$task['title']).'"><span class="pp-task__box" aria-hidden="true">'.panel_icon('tick',18).'</span></label>';
    echo '<div class="pp-task__body">';
    echo '<p class="pp-task__title" data-pp-task-title>'.h((string)$task['title']).'</p>';
    echo '<p class="pp-task__desc" data-pp-task-desc'.($description===''?' hidden':'').'>'.h($description).'</p>';
    echo '<div class="pp-task__meta">';
    echo '<span class="pp-chip pp-chip--status pp-chip--'.$statusClass.'" data-pp-task-status>'.h($labels['status'][$status] ?? $status).'</span>';
    echo '<span class="pp-chip pp-chip--priority pp-chip--'.$priority.'" data-pp-task-priority><span class="sr-only">اولویت: </span><span data-pp-task-priority-value>'.h($labels['priority'][$priority] ?? $priority).'</span></span>';
    if ($dueLabel!=='') echo '<span class="pp-task__due pp-task__due--'.$due.'">'.panel_icon('calendar',18).'<span data-pp-task-due-label>'.h($dueLabel).'</span></span>';
    echo '<span class="pp-task__stamp">آخرین تغییر '.h(jdate((string)$task['updated_at'])).'</span>';
    echo '</div></div>';
    echo '<div class="pp-task__actions">';
    echo '<button type="button" class="pp-chip-btn pp-chip-btn--edit" data-pp-task-open aria-label="'.h('ویرایش کار '.$task['title']).'">'.panel_icon('pencil',22).'</button>';
    echo '<form class="pp-task__delete" action="'.h(url('workspace/tasks')).'" method="post" data-pp-form><input type="hidden" name="csrf" value="'.h(csrf()).'"><input type="hidden" name="action" value="delete"><input type="hidden" name="id" value="'.$id.'"><input type="hidden" name="project_id" value="'.(int)$task['project_id'].'"><input type="hidden" name="revision" value="'.(int)$task['revision'].'"><button class="pp-chip-btn" data-confirm="'.h('کار «'.$task['title'].'» حذف شود؟ این کار بازگشتی ندارد.').'" aria-label="'.h('حذف کار '.$task['title']).'">'.panel_icon('trash',24).'</button></form>';
    echo '</div>';
    echo '</div>';

    // -- Edit mode: a popup that holds the whole task, opened by its pencil
    echo '<dialog class="pp-modal pp-task__modal" id="task-'.$id.'-panel" data-pp-task-modal aria-labelledby="task-'.$id.'-edit-title"><div class="pp-modal__panel">';
    echo '<header class="pp-modal__head"><div><h2 id="task-'.$id.'-edit-title">ویرایش کار</h2><p>عنوان، توضیح، وضعیت، اولویت و مهلت را همان‌جا که هست تغییر بده.</p></div><button type="button" class="pp-chip-btn" data-pp-task-close aria-label="بستن">'.panel_icon('close',20).'</button></header>';
    echo '<form class="pp-modal__body pp-task__form" action="'.h(url('workspace/tasks')).'" method="post" data-pp-task-form><input type="hidden" name="csrf" value="'.h(csrf()).'"><input type="hidden" name="action" value="update"><input type="hidden" name="id" value="'.$id.'"><input type="hidden" name="project_id" value="'.(int)$task['project_id'].'"><input type="hidden" name="revision" value="'.(int)$task['revision'].'">';
    echo '<div class="pp-form-grid">'
        .'<label class="pp-form-field pp-form-field--wide"><span class="pp-field__label">عنوان</span><input name="title" maxlength="'.PP_TASK_TITLE_CHARS.'" value="'.h((string)$task['title']).'" autocomplete="off"></label>'
        .'<label class="pp-form-field pp-form-field--wide"><span class="pp-field__label">توضیح <small>اختیاری</small></span><textarea name="description" rows="4" maxlength="'.PP_TASK_DESCRIPTION_CHARS.'">'.h((string)$task['description']).'</textarea></label>'
        .'</div>';
    echo '<div class="pp-form-grid pp-form-grid--controls">'
        .'<div class="pp-form-field"><span class="pp-field__label">وضعیت</span>'.pp_select('task-'.$id.'-status','وضعیت','status',$labels['status'],$status).'</div>'
        .'<div class="pp-form-field"><span class="pp-field__label">اولویت</span>'.pp_select('task-'.$id.'-priority','اولویت','priority',$labels['priority'],$priority).'</div>'
        .'<div class="pp-form-field"><span class="pp-field__label">مهلت</span>'.pp_date('task-'.$id.'-due','مهلت','due_at',isset($task['due_at']) ? (string)$task['due_at'] : null).'</div>'
        .'</div>';
    echo '<footer class="pp-modal__foot"><span class="pp-save-state" data-pp-save-state data-state="idle"></span><button type="button" class="pp-btn pp-btn--ghost" data-pp-task-close>انصراف</button><button class="pp-btn pp-btn--primary" data-pp-task-save>ذخیره</button></footer></form>';
    echo '</div></dialog>';
    echo '</li>';
}

/* ---- The page ----------------------------------------------------------- */

// The one script every page here needs, cache-keyed by the file itself so a
// deploy can never hide behind a version string nobody bumped.
function pp_script_tag(string $file): string {
    $stamp=@filemtime(__DIR__.'/../public/assets/'.$file);
    return '<script src="/assets/'.h($file).'?v='.($stamp===false?'1':(string)$stamp).'" defer></script>';
}

function pp_project_page(array $u,array $project): void {
    $userId=(int)$u['id']; $projectId=(int)$project['project_id'];
    $rules=pp_organize_rules($u);
    $categories=project_category_list($userId);
    $categoryName='';
    if ($project['category_id']!==null) foreach ($categories as $category) if ((int)$category['id']===(int)$project['category_id']) $categoryName=(string)$category['name'];
    $tags=pp_project_tags($userId,$projectId);
    $notes=pp_notes($userId,$projectId);
    $taskRows=pp_tasks($userId,$projectId);

    $openTasks=0; $doneTasks=0;
    foreach ($taskRows as $task) { if ($task['status']==='done') $doneTasks++; else $openTasks++; }

    echo pp_script_tag('productivity.js');
    echo '<main class="panel-content pp-hub" data-pp-hub data-project="'.$projectId.'" data-csrf="'.h(csrf()).'">';
    echo '<a class="pp-back" href="'.h(url('dashboard/projects')).'">'.panel_icon('chevron',18).' بازگشت به پروژه‌ها</a>';

    // -- The header: what the project is, then one line holding every badge and
    //    both actions, then a brief that says something only this project can.
    echo '<header class="pp-head">';
    echo '<div class="pp-head__title"><span class="pn-eyebrow">سازمان پروژه</span><h1>'.h((string)$project['title']).'</h1></div>';
    echo '<div class="pp-head__line"><ul class="pp-head__chips">';
    if ((int)$project['catalog_index']>=100) echo '<li class="pp-head__chip">'.panel_icon('badge',18).' پروژهٔ کاتالوگ '.fa((int)$project['catalog_index']-99).'</li>';
    else echo '<li class="pp-head__chip">'.panel_icon('folder',18).' میزکار آزاد</li>';
    echo '<li class="pp-head__chip'.($categoryName===''?' pp-head__chip--muted':'').'">'.panel_icon('grid',18).($categoryName!==''?' '.h($categoryName):' بدون دسته').'</li>';
    if (!$rules['paid']) echo '<li class="pp-head__chip pp-head__chip--lock">'.panel_icon('chain',18).' دسته و برچسب: پلن پرو</li>';
    echo '</ul><div class="pp-head__actions">';
    linkto('dashboard/workspace/'.$projectId,'بازکردن میزکار','pp-btn pp-btn--primary');
    linkto('dashboard/projects','فهرست پروژه‌ها','pp-btn pp-btn--ghost');
    echo '</div></div>';

    $brief=[];
    $brief[]=$categoryName!=='' ? 'دستهٔ این پروژه «'.$categoryName.'» است.' : 'این پروژه هنوز دسته‌ای ندارد.';
    if ($rules['paid']) $brief[]=$tags ? fa(count($tags)).' برچسب روی آن نشسته است.' : 'هنوز برچسبی روی آن ننشسته‌ای.';
    else $brief[]='دسته‌بندی و برچسب در پلن پرو فعال می‌شود؛ یادداشت و کار در پلن رایگان باز است.';
    $brief[]=$openTasks>0
        ? fa($openTasks).' کار باز و '.fa($doneTasks).' کار بسته دارد.'
        : 'همهٔ کارهایش بسته شده است.';
    $brief[]='یادداشت‌ها و کارهای این صفحه به فایل‌های میزکار دست نمی‌زنند؛ فایل و اجرای کد همان‌جا می‌مانند.';
    echo '<p class="pp-head__brief">'.h(implode(' ',$brief)).'</p>';
    echo '</header>';

    // -- Notes take the full width: the rail is horizontal, and a rail needs room.
    pp_notes_section($u,$project);

    // -- Organisation and the project's figures share the row underneath.
    echo '<div class="pp-cols">';
    pp_organize_section($u,$project,$rules);
    echo '<section class="pp-card pp-meta" aria-labelledby="pp-meta-title">';
    echo '<header class="pp-meta__head"><h2 id="pp-meta-title">'.panel_icon('spark',20).' اطلاعات پروژه</h2></header>';
    echo '<dl class="pp-meta__list">'
        .'<div class="pp-meta__row"><dt>'.panel_icon('file',20).'<span>حجم فایل</span></dt><dd>'.pp_bytes((int)$project['bytes']).'</dd></div>'
        .'<div class="pp-meta__row"><dt>'.panel_icon('version',20).'<span>نسخه</span></dt><dd>'.fa((int)$project['revision']).'</dd></div>'
        .'<div class="pp-meta__row"><dt>'.panel_icon('clock',20).'<span>آخرین تغییر</span></dt><dd>'.h(jdate((string)$project['updated_at'])).'</dd></div>'
        .'<div class="pp-meta__row"><dt>'.panel_icon('note',20).'<span>یادداشت</span></dt><dd>'.fa(count($notes)).'</dd></div>'
        .'<div class="pp-meta__row"><dt>'.panel_icon('check',20).'<span>کار</span></dt><dd>'.fa(count($taskRows)).'</dd></div>'
        .'</dl>';
    // The project's tags live here, at the foot of its information card, so the
    // first section of the page stays about the project itself and the tags read
    // as one more fact about it.
    if ($rules['paid']) pp_meta_tags_block($tags);
    echo '</section>';
    echo '</div>';

    pp_tasks_section($u,$project);
    echo '</main>';
}

/* ---- Every note of the project, on its own page ------------------------- */

function pp_notes_page(array $u,array $project): void {
    $userId=(int)$u['id']; $projectId=(int)$project['project_id'];
    $notes=pp_notes($userId,$projectId);
    $hubHref=url('dashboard/projects/'.$projectId);

    echo pp_script_tag('productivity.js');
    echo '<main class="panel-content pp-hub pp-allnotes" data-pp-allnotes data-project="'.$projectId.'" data-csrf="'.h(csrf()).'">';

    // Title and both ways out on one line, exactly as the hub states its own.
    echo '<header class="pp-head pp-head--page">';
    echo '<div class="pp-head__title"><span class="pn-eyebrow">'.h((string)$project['title']).'</span><h1>همهٔ یادداشت‌ها</h1></div>';
    echo '<div class="pp-head__line"><ul class="pp-head__chips"><li class="pp-head__chip">'.panel_icon('note',18).' '.fa(count($notes)).' یادداشت</li></ul>';
    echo '<div class="pp-head__actions">';
    echo '<a class="pp-btn pp-btn--ghost" href="'.h($hubHref).'">'.panel_icon('chevron',18).' بازگشت به سازمان پروژه</a>';
    echo '<button type="button" class="pp-btn pp-btn--primary" data-pp-notes-edit data-pp-requires-js>'.panel_icon('note',18).' ویرایش یادداشت‌ها</button>';
    echo '</div></div>';
    echo '<p class="pp-head__brief">'.($notes
        ? 'همهٔ یادداشت‌های این پروژه، تازه‌ترین اول. هر یادداشت را همین‌جا ویرایش کن؛ تغییر همان لحظه ذخیره می‌شود.'
        : 'این پروژه هنوز یادداشتی ندارد. از سازمان پروژه یکی اضافه کن؛ همین‌جا فهرست می‌شود.').'</p>';
    echo '</header>';

    echo '<p class="pp-status" role="status" aria-live="polite" data-pp-note-message></p>';

    echo '<section class="pp-card pp-allnotes__board" aria-label="یادداشت‌های پروژه" data-pp-notes data-project="'.$projectId.'">';
    echo '<div class="pp-notes__empty"'.($notes?' hidden':'').' data-pp-notes-empty><span aria-hidden="true">'.panel_icon('note',28).'</span><strong>هنوز یادداشتی نداری</strong><p>اولین یادداشت را از سازمان پروژه بنویس.</p></div>';
    echo '<ul class="pp-notes__rail pp-notes__rail--all" data-pp-notes-list>';
    foreach ($notes as $note) pp_note_item($note);
    echo '</ul>';
    echo '</section>';

    pp_notes_editor($projectId,$notes);
    echo '</main>';
}

// The popup the "edit notes" button opens: choose a note, see what it says now,
// write what it should say, and apply. It posts the same fields the inline form
// does, revision included, so an edit made elsewhere is still refused.
function pp_notes_editor(int $projectId,array $notes): void {
    if (!$notes) return;
    $options=[];
    $data=[];
    foreach ($notes as $note) {
        $label=trim((string)$note['title']);
        if ($label==='') $label=mb_substr(trim((string)$note['body']),0,48);
        if ($label==='') $label='یادداشت بی‌عنوان';
        $options[(string)(int)$note['id']]=$label;
        $data[]=['id'=>(int)$note['id'],'title'=>(string)$note['title'],'body'=>(string)$note['body'],'revision'=>(int)$note['revision'],'updated_label'=>jdate((string)$note['updated_at'])];
    }
    echo '<dialog class="pp-modal" data-pp-notes-modal aria-labelledby="pp-notes-modal-title">';
    echo '<div class="pp-modal__panel">';
    echo '<header class="pp-modal__head"><div><h2 id="pp-notes-modal-title">ویرایش یادداشت‌ها</h2><p>یادداشت را انتخاب کن، متن تازه را بنویس و تغییرات را اعمال کن.</p></div>'
        .'<button type="button" class="pp-chip-btn" data-pp-notes-close aria-label="بستن">'.panel_icon('close',20).'</button></header>';
    echo '<form class="pp-modal__body" action="'.h(url('workspace/notes')).'" method="post" data-pp-notes-editor>'
        .'<input type="hidden" name="csrf" value="'.h(csrf()).'"><input type="hidden" name="action" value="save"><input type="hidden" name="project_id" value="'.$projectId.'">'
        .'<input type="hidden" name="id" value="'.array_key_first($options).'" data-pp-notes-editor-id>'
        .'<input type="hidden" name="revision" value="'.(int)($data[0]['revision'] ?? 1).'" data-pp-notes-editor-revision>'
        .'<div class="pp-form-field">'.pp_select('pp-notes-picker','یادداشت','',$options,(string)array_key_first($options),'pp-select--wide','data-pp-notes-picker').'</div>'
        .'<label class="pp-form-field"><span class="pp-field__label">عنوان</span><input name="title" maxlength="'.PP_NOTE_TITLE_CHARS.'" autocomplete="off" data-pp-notes-editor-title></label>'
        .'<label class="pp-form-field"><span class="pp-field__label">متن</span><textarea name="body" rows="7" maxlength="'.PP_NOTE_BODY_CHARS.'" data-pp-notes-editor-body></textarea></label>'
        .'<footer class="pp-modal__foot"><span class="pp-save-state" data-pp-notes-editor-state data-state="idle"></span>'
        .'<button class="pp-btn pp-btn--ghost" type="button" data-pp-notes-close>انصراف</button>'
        .'<button class="pp-btn pp-btn--primary">اعمال تغییرات</button></footer>'
        .'</form>';
    echo '</div></dialog>';
    echo '<script type="application/json" data-pp-notes-data>'.json_encode($data,JSON_UNESCAPED_UNICODE|JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT).'</script>';
}
