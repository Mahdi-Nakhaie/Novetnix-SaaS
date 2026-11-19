<?php
declare(strict_types=1);

function ws_assets(): void {
    echo '<link rel="stylesheet" href="/assets/workspace.css?v=25"><script src="/assets/workspace.js?v=21" defer></script>';
}
function ws_form(string $action): void {
    echo '<form action="/workspace/'.h($action).'" method="post" enctype="multipart/form-data" class="stack-form" data-ws-form><input type="hidden" name="csrf" value="'.h(csrf()).'">';
}
function ws_category_assign_form(array $row,array $categories,array $rules): void {
    $current=$row['category_id']===null ? '' : (string)(int)$row['category_id'];
    echo '<form class="pn-project__category" action="/workspace/category/assign" method="post" data-ws-form><input type="hidden" name="csrf" value="'.h(csrf()).'"><input type="hidden" name="project_id" value="'.(int)$row['project_id'].'"><label>دسته‌بندی<select name="category_id"'.($rules['assignable']?'':' disabled').'>';
    echo '<option value="">بدون دسته‌بندی</option>';
    foreach ($categories as $category) echo '<option value="'.(int)$category['id'].'"'.($current===(string)(int)$category['id']?' selected':'').'>'.h($category['name']).'</option>';
    echo '</select></label><button class="pn-btn pn-btn--ghost"'.($rules['assignable']?'':' disabled').'>ذخیره</button></form>';
    if (!$rules['assignable']) echo '<p class="pn-project__note">اختصاص دسته‌بندی به پروژه با پلن برنزی و بالاتر فعال می‌شود.</p>';
    elseif ($current!=='') { echo '<form class="pn-project__note" action="/workspace/category/assign" method="post" data-ws-form><input type="hidden" name="csrf" value="'.h(csrf()).'"><input type="hidden" name="project_id" value="'.(int)$row['project_id'].'"><input type="hidden" name="category_id" value=""><button class="pn-link-button">برداشتن از دسته‌بندی</button></form>'; }
}
function ws_categories_panel(array $u,array $rules): void {
    $categories=project_category_list((int)$u['id']);
    $count=count($categories); $limit=$rules['limit'];
    echo '<section class="pn-projects__section pn-categories"><div class="pn-projects__head"><h2>دسته‌بندی پروژه‌ها</h2><span>'.fa($count).($limit!==null?' از '.fa($limit):'').' دسته</span></div>';
    echo '<p class="pn-categories__lead">پروژه‌های شخصی‌ات را دسته‌بندی کن تا بین تمرین‌ها، پروژه‌های آزاد و کارهای دوره گم نشوی. حذف یک دسته‌بندی، پروژه‌های آن را حذف نمی‌کند.</p>';
    if ($categories) {
        echo '<ul class="pn-categories__list">';
        foreach ($categories as $category) {
            $projects=(int)($category['project_count'] ?? 0);
            $countLabel=$projects===0 ? 'بدون پروژه' : fa($projects).' پروژه';
            echo '<li class="pn-category"><div class="pn-category__main"><h3>'.h($category['name']).'</h3>'.($category['description']!==''?'<p>'.nl2br(h((string)$category['description'])).'</p>':'').'<span'.($projects===0?' class="is-zero"':'').'>'.$countLabel.'</span></div><div class="pn-category__actions">';
            if ($projects>0) echo '<a class="pn-link-button" href="/dashboard/projects?category='.(int)$category['id'].'">دیدن پروژه‌ها</a>';
            if ($rules['editable']) {
                echo '<details class="pn-category__edit"><summary>ویرایش</summary>';
                ws_form('category/update'); echo '<input type="hidden" name="id" value="'.(int)$category['id'].'"><input type="hidden" name="revision" value="'.(int)$category['revision'].'"><label>نام<input name="name" required maxlength="'.(int)$rules['name_chars'].'" value="'.h($category['name']).'"></label><label>توضیحات<textarea name="description" rows="2" maxlength="2000">'.h($category['description']).'</textarea></label><button class="pn-btn pn-btn--primary">ذخیره تغییرات</button></form>';
                ws_form('category/delete'); echo '<input type="hidden" name="id" value="'.(int)$category['id'].'"><button class="pn-btn pn-btn--ghost pn-btn--danger" data-confirm="«'.h($category['name']).'» حذف شود؟ پروژه‌های آن بدون دسته‌بندی می‌مانند و حذف نمی‌شوند.">حذف دسته‌بندی</button></form></details>';
            }
            echo '</div></li>';
        }
        echo '</ul>';
    } else {
        echo '<p class="pn-categories__empty">هنوز دسته‌بندی نساخته‌ای. اولین دسته را با یک نام بساز؛ مثلاً «تمرین‌های پایتون» یا «پروژه‌های آزاد».</p>';
    }
    echo '<details class="pn-categories__create"'.($categories?'':' open').'><summary>دسته‌بندی جدید</summary>';
    ws_form('category/create'); echo '<label>نام دسته‌بندی<input name="name" required maxlength="'.(int)$rules['name_chars'].'" placeholder="مثلاً تمرین‌های پایتون" autocomplete="off"></label><label>توضیحات<input name="description" maxlength="2000" placeholder="اختیاری" autocomplete="off"></label><button class="pn-btn pn-btn--primary">ساخت دسته‌بندی</button></form></details>';
    if (!$rules['paid']) echo '<p class="pn-categories__note">پلن رایگان: ساخت و مشاهدهٔ دسته‌بندی. ویرایش دسته و اختصاص پروژه در پلن برنزی و بالاتر فعال است.</p>';
    elseif ($limit!==null && $count>=$limit) echo '<p class="pn-categories__note">سقف دسته‌بندی‌های حساب پر شده است؛ برای ساخت دستهٔ تازه یکی را حذف کن.</p>';
    echo '</section>';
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
    $topicTotal=[]; foreach (PROJECTS as $p) $topicTotal[$p['topic']]=(int)($topicTotal[$p['topic']] ?? 0)+1;
    $topicStarted=[]; foreach (array_keys($byIndex) as $index) { $t=PROJECTS[$index]['topic'] ?? ''; $topicStarted[$t]=(int)($topicStarted[$t] ?? 0)+1; }

    echo '<section class="pn-projects ws-index">';
    echo '<header class="pn-projects__hero"><div class="pn-projects__intro"><span class="pn-eyebrow">میزکار پایتون</span><h1>پروژه‌های من</h1><p>هر چیزی که در فضای یادگیری ساختی، همان‌جاست: فایل‌ها، اجراها و امتیاز واقعی. یک پروژه انتخاب کن یا از صفر شروع کن.</p><div class="pn-projects__actions">';
    ws_form('create'); echo '<label class="sr-only" for="pn-new-project">نام پروژهٔ جدید</label><input id="pn-new-project" name="title" required maxlength="180" value="پروژه پایتون" placeholder="نام پروژه"><button class="pn-btn pn-btn--primary">ساخت پروژهٔ خالی</button></form>';
    linkto('projects','دیدن کاتالوگ پروژه‌ها','pn-btn pn-btn--ghost');
    echo '</div></div><dl class="pn-projects__kpis"><div><dt>پروژهٔ فعال</dt><dd>'.fa($live).'</dd></div><div><dt>تمرین تأییدشده</dt><dd>'.fa(count($doneKeys)).'</dd></div><div><dt>امتیاز تجربه</dt><dd>'.fa($totalXp).'</dd></div><div><dt>در سطل بازیافت</dt><dd>'.fa($trash).'</dd></div></dl></header>';
    echo '<p role="status" aria-live="polite" data-ws-message></p>';
    ws_categories_panel($u,$rules);

    $categoryFilter=$_GET['category'] ?? '';
    $categoryFilter=is_string($categoryFilter) ? $categoryFilter : '';
    $categoryIds=array_map('intval',array_column($categories,'id'));
    if ($categoryFilter!=='uncategorized' && !(ctype_digit($categoryFilter) && in_array((int)$categoryFilter,$categoryIds,true))) $categoryFilter='';
    echo '<div class="pn-projects__section" data-category-section>';

    echo '<div class="pn-projects__head"><h2>میزکارهای فعال</h2><span>'.fa($live).' میزکار</span></div>';
    $activeRows=array_values(array_filter($wsRows,fn(array $row): bool=>$row['deleted_at']===null));
    if ($categories) {
        echo '<nav class="pn-projects__scope" aria-label="فیلتر بر اساس دسته‌بندی"><a href="/dashboard/projects"'.($categoryFilter===''?' aria-current="page"':'').'>همه <span>'.fa($live).'</span></a>';
        foreach ($categories as $category) {
            $count=(int)$category['project_count'];
            echo '<a href="/dashboard/projects?category='.(int)$category['id'].'"'.($categoryFilter===(string)$category['id']?' aria-current="page"':'').'>'.h($category['name']).' <span>'.fa($count).'</span></a>';
        }
        $uncategorized=count(array_filter($activeRows,fn(array $row): bool=>$row['category_id']===null));
        if ($uncategorized>0 || $categoryFilter==='uncategorized') echo '<a href="/dashboard/projects?category=uncategorized"'.($categoryFilter==='uncategorized'?' aria-current="page"':'').'>بدون دسته‌بندی <span>'.fa($uncategorized).'</span></a>';
        echo '</nav>';
        if ($categoryFilter!=='') {
            $activeRows=array_values(array_filter($activeRows,$categoryFilter==='uncategorized'
                ? fn(array $row): bool=>$row['category_id']===null
                : fn(array $row): bool=>(int)$row['category_id']===(int)$categoryFilter));
        }
    }
    if (!$activeRows && $categoryFilter!=='') {
        // Filtered empty: the account may still hold projects elsewhere, so this
        // must not read like the "you have no projects yet" onboarding state.
        echo '<div class="pn-projects__empty is-filtered"><strong>'.($categoryFilter==='uncategorized'?'همهٔ پروژه‌های فعال دسته‌بندی شده‌اند':'در این دسته‌بندی پروژهٔ فعالی نیست').'</strong><p>'.($categoryFilter==='uncategorized'?'پروژه‌های تازه‌ای که بسازی و دسته انتخاب نکنی، همین‌جا دیده می‌شوند.':'از هر کارت پروژه، دستهٔ آن را از فهرست انتخاب کن یا یک پروژهٔ تازه بساز.').'</p><a class="pn-btn pn-btn--ghost" href="/dashboard/projects">دیدن همهٔ پروژه‌ها</a></div>';
    } elseif (!$activeRows) {
        echo '<div class="pn-projects__empty"><strong>هنوز میزکاری نداری</strong><p>یک چالش را از کاتالوگ انتخاب کن یا پروژهٔ خالی بساز؛ فایل‌ها و تاریخچهٔ اجرا در حساب خودت ذخیره می‌شوند.</p>';
        linkto('dashboard/challenges','انتخاب از چالش‌ها','pn-btn pn-btn--primary'); echo '</div>';
    } else {
        echo '<div class="pn-projects__grid">';
        foreach ($activeRows as $row) {
            $index=(int)$row['catalog_index']-100; $def=$index>=0 ? (PROJECTS[$index] ?? null) : null;
            $done=$def && isset($doneSet[$def['key']]);
            $currentCategory=$row['category_id']===null ? null : (int)$row['category_id'];
            echo '<article class="pn-project"><div class="pn-project__top"><span class="pn-project__topic">'.h($def['topic'] ?? 'میزکار آزاد').($currentCategory!==null && isset($categoryNames[$currentCategory]) ? ' · '.h($categoryNames[$currentCategory]) : '').'</span><span class="pn-status '.($done?'pn-status--done':'pn-status--run').'">'.($done?'تأییدشده':'در جریان').'</span></div><h3>'.h($row['title']).'</h3>';
            if ($def) echo '<p class="pn-project__desc">'.h($def['goal']).'</p>';
            echo '<dl class="pn-project__meta"><div><dt>فایل</dt><dd>'.fa($row['bytes']).' بایت</dd></div><div><dt>نسخه</dt><dd>'.fa($row['revision']).'</dd></div><div><dt>آخرین تغییر</dt><dd>'.h(jdate((string)$row['updated_at'])).'</dd></div></dl><div class="pn-project__foot">';
            linkto('dashboard/workspace/'.(int)$row['project_id'],'بازکردن میزکار','pn-btn pn-btn--primary');
            if ($def) linkto('project/'.(int)$index,'راهنمای پروژه','pn-btn pn-btn--ghost');
            echo '</div>';
            if ($categories) ws_category_assign_form($row,$categories,$rules);
            echo '</article>';
        }
        echo '</div>';
    }
    echo '</div>';

    if ($trash>0) {
        echo '<details class="pn-projects__trash"><summary>سطل بازیافت · '.fa($trash).' پروژه</summary><p>پروژه‌های حذف‌شده تا بازیابی، بخشی از سهمیهٔ شما را اشغال می‌کنند.</p><div class="pn-projects__grid">';
        foreach ($wsRows as $row) {
            if ($row['deleted_at']===null) continue;
            echo '<article class="pn-project is-trashed"><h3>'.h($row['title']).'</h3><p class="pn-project__desc">حذف‌شده در '.h(jdate((string)$row['deleted_at'])).'</p><dl class="pn-project__meta"><div><dt>فایل</dt><dd>'.fa($row['bytes']).' بایت</dd></div><div><dt>نسخه</dt><dd>'.fa($row['revision']).'</dd></div></dl><div class="pn-project__foot">';
            ws_form('restore'); echo '<input type="hidden" name="id" value="'.(int)$row['project_id'].'"><input type="hidden" name="revision" value="'.(int)$row['revision'].'"><button class="pn-btn pn-btn--ghost">بازیابی پروژه</button></form></div></article>';
        }
        echo '</div></details>';
    }

    echo '<div class="pn-projects__section"><div class="pn-projects__head"><h2>تمرین‌های منتشرشده</h2><span>'.fa(count($templates)).' تمرین در دسترس</span></div>';
    if (!$templates) {
        echo '<div class="pn-projects__empty"><strong>فعلاً تمرین منتشرشده‌ای نیست</strong><p>تمرین‌های کدنویسی دوره‌ها به‌محض انتشار، همین‌جا و در همین میزکار ظاهر می‌شوند.</p></div>';
    } else {
        echo '<div class="pn-projects__grid pn-projects__grid--templates">';
        foreach ($templates as $template) {
            echo '<article class="pn-project"><div class="pn-project__top"><span class="pn-project__topic">تمرین دوره</span></div><h3>'.h($template['title']).'</h3><p class="pn-project__desc">'.h((string)$template['instructions']).'</p><div class="pn-project__foot">';
            ws_form('create'); echo '<input type="hidden" name="template_id" value="'.(int)$template['id'].'"><button class="pn-btn pn-btn--primary">شروع یا ادامه</button></form></div></article>';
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

    echo '<details class="pn-projects__picker"><summary>انتخاب چالش از کاتالوگ <span>'.fa(count(PROJECTS)).' پروژه</span></summary>';
    foreach ($topicStarted as $topic=>$count) echo '<p class="pn-projects__topic-note">'.h($topic).': '.fa($count).' از '.fa($topicTotal[$topic] ?? 0).' پروژه شروع شده</p>';
    echo '<div class="pn-projects__grid pn-projects__grid--compact">';
    foreach (PROJECTS as $index=>$p) {
        $ws=$byIndex[$index] ?? null; $done=isset($doneSet[$p['key']]);
        $state=$done?'pn-status--done':($ws?'pn-status--run':'pn-status--idle');
        $label=$done?'تأییدشده':($ws?'در جریان':'شروع‌نشده');
        echo '<article class="pn-project is-compact"><div class="pn-project__top"><span class="pn-project__topic">'.h($p['topic']).'</span><span class="pn-status '.$state.'">'.$label.'</span></div><h3><a href="/project/'.$index.'">'.h($p['title']).'</a></h3><dl class="pn-project__meta"><div><dt>سطح</dt><dd>'.h($p['level']).'</dd></div><div><dt>زمان</dt><dd>'.fa((int)$p['minutes']).' دقیقه</dd></div><div><dt>جایزه</dt><dd>'.fa((int)$p['xp']).' XP</dd></div></dl><div class="pn-project__foot">';
        if ($ws) linkto('dashboard/workspace/'.(int)$ws['project_id'],'ادامه','pn-btn pn-btn--ghost');
        else { ws_form('create'); echo '<input type="hidden" name="challenge_index" value="'.$index.'"><button class="pn-btn pn-btn--ghost">شروع در میزکار</button></form>'; }
        echo '</div></article>';
    }
    echo '</div></details>';
    echo '</section>';
}

function ws_challenge_card(array $p,int $index,?array $workspace,bool $done): void {
    $level=(string)$p['level'];
    $state=$done ? 'done' : ($workspace && $workspace['deleted_at']===null ? 'active' : ($workspace ? 'restore' : 'new'));
    $labels=['done'=>['pn-status--done','تأییدشده'],'active'=>['pn-status--run','در جریان'],'restore'=>['pn-status--idle','در سطل بازیافت'],'new'=>['pn-status--idle','شروع‌نشده']];
    echo '<article class="pn-challenge is-'.$state.'" id="challenge-'.$index.'" data-challenge data-topic="'.h($p['topic']).'" data-level="'.h($level).'" data-state="'.$state.'">';
    echo '<div class="pn-challenge__top"><span class="pn-challenge__index" aria-hidden="true">'.fa($index+1).'</span><span class="pn-challenge__topic">'.h($p['topic']).'</span><span class="pn-challenge__level">'.h($level).'</span><span class="pn-status '.$labels[$state][0].'">'.$labels[$state][1].'</span></div>';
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
    foreach (PROJECTS as $p) { $topics[$p['topic']]=true; $levels[$p['level']]=true; }

    echo '<section class="pn-challenges ws-challenges">';
    echo '<header class="pn-challenges__hero"><div class="pn-challenges__intro"><div class="pn-challenges__title"><span class="pn-eyebrow">تمرین، اجرا، پیشرفت</span><h1>چالش‌های پایتون و داده</h1><p>'.$total.' مسئلهٔ واقعی با هدف، معیار موفقیت و دیتاست مشخص. داخل میزکار بنویس، ارزیابی کن و XP واقعی بگیر — هر مسئله فقط یک‌بار امتیاز دارد.</p></div><dl class="pn-challenges__kpis"><div><dt>تأییدشده</dt><dd>'.fa($doneCount).' <small>از '.fa($total).'</small></dd></div><div><dt>در جریان</dt><dd>'.fa($activeCount).'</dd></div><div><dt>XP چالش‌ها</dt><dd>'.fa($totalXp).'</dd></div><div><dt>پیشرفت</dt><dd>'.fa($total>0?(int)round($doneCount/$total*100):0).'٪</dd></div></dl><div class="pn-challenge-filters" role="group" aria-label="فیلتر چالش‌ها"><input type="search" id="pn-challenge-search" placeholder="جست‌وجوی عنوان…" aria-label="جست‌وجوی چالش" data-challenge-search>';
    echo '<select data-challenge-filter="topic" aria-label="موضوع"><option value="">همهٔ موضوع‌ها</option>';
    foreach (array_keys($topics) as $topic) echo '<option value="'.h($topic).'">'.h($topic).'</option>';
    echo '</select><select data-challenge-filter="level" aria-label="سطح"><option value="">همهٔ سطح‌ها</option>';
    foreach (array_keys($levels) as $level) echo '<option value="'.h($level).'">'.h($level).'</option>';
    echo '</select><select data-challenge-filter="state" aria-label="وضعیت"><option value="">همهٔ وضعیت‌ها</option><option value="new">شروع‌نشده</option><option value="active">در جریان</option><option value="done">تأییدشده</option></select></div></div></header>';
    echo '<p role="status" aria-live="polite" data-ws-message></p>';

    $p=PROJECTS[$weeklyIndex];
    echo '<article class="pn-weekly" id="weekly-challenge"><div class="pn-weekly__copy"><span class="pn-weekly__label">چالش هفتگی</span><h2>'.h($p['title']).'</h2><p>'.h($p['goal']).'</p><p class="pn-weekly__dates">از '.h(jdate($weekly['start'])).' تا '.h(jdate(gmdate('Y-m-d H:i:s',strtotime($weekly['end'].' UTC')-1))).' · تعویض دوشنبه، ۰۰:۰۰ UTC</p></div><div class="pn-weekly__action"><span class="pn-weekly__xp">'.fa((int)$p['xp']).' XP با ارزیابی موفق</span>';
    if ($weeklyDone) echo '<span class="pn-status pn-status--done">این هفته تأیید شد</span>';
    elseif ($weeklyWs && $weeklyWs['deleted_at']===null) linkto('dashboard/workspace/'.(int)$weeklyWs['project_id'],'ادامهٔ چالش هفته','pn-btn pn-btn--primary');
    else { ws_form('create'); echo '<input type="hidden" name="challenge_index" value="'.$weeklyIndex.'"><button class="pn-btn pn-btn--primary">شروع چالش هفته</button></form>'; }
    echo '<a class="pn-weekly__link" href="#challenge-'.$weeklyIndex.'">دیدن در فهرست</a></div></article>';

    echo '<div class="pn-challenges__head"><h2>همهٔ چالش‌ها</h2><span data-challenge-count>'.fa($total).' چالش</span></div>';
    echo '<p class="pn-challenges__note">امتیاز هر مسئله فقط یک بار ثبت می‌شود؛ شروع یا اجرای عادی جایزه ندارد و پایان هفته دسترسی تمرین را نمی‌بندد.</p>';
    echo '<div class="pn-challenges__grid">';
    foreach (PROJECTS as $index=>$p) ws_challenge_card($p,(int)$index,$workspaces[$index] ?? null,isset($doneSet[$p['key']]));
    echo '</div><p class="pn-challenges__empty" data-challenge-empty hidden>چالشی با این فیلتر پیدا نشد. فیلترها را پاک کن تا همهٔ '.fa($total).' چالش را ببینی.</p></section>';
}
function ws_editor(array $u,int $id): void {
    $row=ws_owned((int)$u['id'],$id); $definition=lp_definition((int)$row['catalog_index']); ws_assets();
    $limits=ws_limits($u);
    echo '<main class="panel-content ws-editor" data-ws-project="'.$id.'" data-csrf="'.h(csrf()).'"><div class="panel-heading ws-heading"><div><span class="eyebrow" lang="en" dir="ltr">NOVENTIX / PYTHON STUDIO</span><h1>'.h($row['title']).'</h1><p>بنویس، اجرا کن و بساز؛ کد در محیط ایزولهٔ سرور خودمان اجرا می‌شود.</p></div><a class="btn btn-outline" href="/dashboard/workspace">پروژه‌های من</a></div><div class="ws-limits"><span>ذخیرهٔ خصوصی</span><span>'.h(ws_limits_label($limits['file'],'فایل')).'</span><span>'.h(ws_limits_label($limits['project'],'پروژه')).'</span><span>اجرای محدود و بدون شبکه</span></div>';
    if ($row['template_id']) {
        $instructions=q('SELECT instructions FROM workspace_templates WHERE id=?',[$row['template_id']])->fetchColumn();
        echo '<details class="panel-card"><summary>راهنمای تمرین</summary><p>'.nl2br(h((string)$instructions)).'</p></details>';
    }
    echo '<p role="status" aria-live="polite" data-ws-message>در حال بارگذاری پروژه…</p><nav class="ws-quick-nav" aria-label="ابزارهای میزکار"><a href="#ws-code">ویرایشگر کد</a><a href="#ws-datasets-title">کتابخانهٔ دیتاست</a><a href="/dashboard/challenges">همهٔ چالش‌ها</a><a href="/dashboard/challenges#weekly-challenge">چالش هفتگی</a></nav>';
    if ($definition) {
        echo '<details class="panel-card ws-challenge-guide" open><summary>راهنمای چالش · '.h($definition['title']).'</summary><p>'.h($definition['goal']).'</p><h3>معیارهای موفقیت</h3><ul>';
        foreach ($definition['criteria'] as $criterion) echo '<li>'.h($criterion).'</li>';
        echo '</ul><p>پس از پیاده‌سازی در main.py، «ارزیابی چالش» را بزنید. '.fa($definition['xp']).' XP فقط برای اولین ارزیابی موفق ثبت می‌شود.</p><a class="ws-text-link" href="/project/'.((int)$row['catalog_index']-100).'">راهنمای کامل و مثال ورودی و خروجی</a></details>';
    }
    echo '<section class="panel-card ws-versions" data-ws-versions aria-labelledby="ws-versions-title" dir="rtl"><header class="ws-versions-head"><div><span class="ws-micro-label" lang="en">VERSION HISTORY</span><h2 id="ws-versions-title">تاریخچهٔ نسخه‌ها</h2></div><button type="button" class="ws-control" data-ws-versions-refresh>به‌روزرسانی</button></header><p class="ws-versions-status" role="status" aria-live="polite" data-ws-versions-status>در حال بارگذاری تاریخچه…</p><div data-ws-versions-locked hidden></div><div class="ws-versions-body" data-ws-versions-body hidden><ol class="ws-timeline" data-ws-timeline></ol><section class="ws-version-detail" data-ws-version-detail hidden aria-live="polite"><div class="ws-version-detail-head"><h3 data-ws-version-title>محتوای نسخه</h3><span class="ws-version-badge" data-ws-version-badge></span></div><div class="ws-version-files" data-ws-version-files></div><pre class="ws-version-preview" data-ws-version-preview dir="ltr" tabindex="0" aria-label="محتوای فایل انتخاب‌شده در این نسخه"></pre><div class="ws-version-compare"><button type="button" class="ws-control" data-ws-compare-open disabled>مقایسه با وضعیت فعلی</button></div><div class="ws-version-diff" data-ws-diff hidden dir="ltr" role="region" aria-label="تفاوت این نسخه با وضعیت فعلی"></div><div class="ws-version-restore"><button type="button" class="ws-restore-button" data-ws-restore-open disabled>بازیابی این نسخه</button><p class="ws-version-restore-note" data-ws-restore-note></p></div></section></div><dialog class="ws-restore-dialog" data-ws-restore-dialog aria-labelledby="ws-restore-title"><form method="dialog"><h2 id="ws-restore-title">جایگزینی محتوای فعلی با این نسخه؟</h2><p class="ws-restore-warning" data-ws-restore-warning></p><p class="ws-restore-detail">نسخه <strong data-ws-restore-target></strong></p><p class="ws-restore-snapshot">وضعیت فعلی پروژه پیش از جایگزینی به‌صورت Snapshot نگهداری می‌شود و نسخه‌های قبلی حذف نمی‌شوند.</p><p class="ws-restore-result" role="status" aria-live="assertive" data-ws-restore-result hidden></p><div class="ws-restore-actions"><button type="submit" value="cancel" class="ws-control" data-ws-restore-cancel>انصراف</button><button type="button" class="ws-restore-confirm" data-ws-restore-confirm>بازیابی نسخه</button></div></form></dialog></section>';
    echo '<details class="panel-card ws-datasets"><summary id="ws-datasets-title"><span class="ws-dataset-heading"><span class="eyebrow">DATA LIBRARY</span><span>کتابخانهٔ دیتاست</span><small>جست‌وجو، بررسی و افزودن داده به پروژه</small></span></summary><div class="ws-dataset-body"><form data-hf-search class="ws-dataset-search"><label for="ws-dataset-query">چه داده‌ای نیاز داری؟<input id="ws-dataset-query" data-hf-query minlength="2" maxlength="80" required placeholder="مثلاً iris یا sales" dir="auto"></label><button class="btn btn-primary" type="submit">جست‌وجوی دیتاست</button></form><div class="ws-dataset-hints"><span>منابع عمومی Hugging Face</span><span>CSV · JSON · TXT</span><span>بدون نیاز به توکن</span></div><details class="ws-dataset-policy"><summary>سهمیه و شرایط دریافت</summary><p>هر فایل حداکثر ۱ مگابایت؛ هر دریافت حداکثر ۱۰ فایل و ۲ مگابایت. دیتاست خصوصی، نیازمند تأیید دسترسی، آرشیو و انتقال به CDN خارجی پشتیبانی نمی‌شود.</p></details><p role="status" aria-live="polite" data-hf-message>نام یا موضوع دیتاست را جست‌وجو کن؛ قبل از دریافت می‌توانی فایل‌ها و مجوز را بررسی کنی.</p><div data-hf-results class="ws-dataset-results"></div><section data-hf-detail hidden aria-label="جزئیات دیتاست"></section><div class="ws-section-heading"><h3>داده‌های این پروژه</h3><button class="btn btn-outline" type="button" data-hf-refresh>به‌روزرسانی وضعیت</button></div><div data-hf-imports></div></div></details>';
    echo '<div class="ws-layout"><aside class="panel-card ws-explorer"><div class="ws-explorer-heading"><div><span class="ws-micro-label" lang="en">EXPLORER</span><h2>فایل‌های پروژه</h2></div><span data-ws-file-count class="ws-count">۰</span></div><div class="ws-toolbar"><button data-ws-action="new-file" disabled>فایل جدید</button><button data-ws-action="new-folder" disabled>پوشه جدید</button></div><form class="ws-create" data-ws-create hidden><label><span data-ws-create-label>نام فایل جدید</span><input data-ws-create-input dir="ltr" maxlength="120" autocomplete="off" spellcheck="false" placeholder="example.py"></label><p class="ws-create-hint" data-ws-create-hint></p><div class="ws-create-actions"><button type="submit" class="ws-control" data-ws-create-submit>تأیید</button><button type="button" class="ws-control" data-ws-create-cancel>انصراف</button></div></form><p class="ws-tree-hint">با کشیدن یک فایل یا پوشه روی پوشهٔ مقصد، آن را منتقل کن. برای ساخت زیرپوشه، ابتدا پوشه را انتخاب کن.</p><div data-ws-tree class="ws-tree" role="tree" aria-label="ساختار فایل‌ها و پوشه‌ها"></div><div class="ws-tree-actions"><button data-ws-action="rename" disabled>تغییر نام</button><button data-ws-action="move" disabled hidden aria-hidden="true">انتقال به پوشه</button><button data-ws-action="remove-file" disabled>حذف</button></div><p class="ws-tree-usage" data-ws-usage></p><a data-ws-download hidden>دانلود نسخه ذخیره‌شده</a><details class="ws-upload-panel" open><summary>افزودن فایل به پروژه</summary><p>فایل داده، کد یا مجموعهٔ ZIP را انتخاب کن.</p><label class="ws-upload-picker">انتخاب فایل‌ها<input data-ws-upload type="file" multiple accept=".py,.csv,.json,.txt,.md,.png,.joblib,.pkl,.npy,.npz"></label><label class="ws-upload-picker">مجموعهٔ فشرده ZIP<input data-ws-zip type="file" accept=".zip"></label><ul class="ws-upload-list" data-ws-upload-list aria-live="polite"></ul><p class="ws-upload-note" data-ws-upload-note>حجم هر فایل و هر پروژه بر اساس پلن حساب شما انتخاب می‌شود.</p><button class="ws-upload-submit" data-ws-action="upload" disabled>بارگذاری فایل‌های انتخابی</button></details></aside><section class="panel-card ws-code-panel"><div class="ws-editor-topbar"><div class="ws-file-tab"><span class="ws-file-indicator" aria-hidden="true"></span><h2 data-ws-filename>فایل را انتخاب کنید</h2></div></div><div class="ws-editor-options"><label>فایل اجرایی<input data-ws-entry value="main.py" dir="ltr" maxlength="160"></label><button class="ws-control" data-ws-action="reload" disabled>بازکردن نسخهٔ سرور</button><p class="ws-entry-note" data-ws-entry-note></p>'.($definition?'<button class="ws-control ws-assess-button" data-ws-action="assess" disabled>ارزیابی چالش</button>':'').'</div><label class="sr-only" for="ws-code">ویرایشگر کد و متن فایل</label><div class="ws-code-wrap" data-ws-code-wrap dir="ltr"><pre aria-hidden="true" data-ws-lines>1</pre><textarea id="ws-code" data-ws-code spellcheck="false" autocapitalize="off" autocomplete="off" autocorrect="off" wrap="off" disabled></textarea></div><div class="ws-image-preview" data-ws-image-preview hidden><img data-ws-image alt="پیش‌نمایش تصویر انتخاب‌شده از پروژه"><p>تصویر ذخیره‌شدهٔ پروژه؛ برای دریافت نسخهٔ اصلی از لینک دانلود استفاده کن.</p></div><div class="ws-editor-status"><span data-ws-editor-status>Python · UTF-8</span><span class="ws-sync" data-ws-sync role="status" aria-live="polite"></span><span>Tab: 4 · Ctrl/Cmd+S</span></div><div class="ws-editor-actions"><button class="ws-control" data-ws-action="save" disabled>ذخیره</button><button class="ws-run-button" data-ws-action="run" disabled><span aria-hidden="true">▷</span> اجرای Python</button><button class="ws-control ws-stop-button" data-ws-action="cancel" disabled>توقف</button></div></section></div><section class="panel-card ws-console"><div class="ws-console-heading"><div><span class="ws-micro-label" lang="en">RUN & RESULTS</span><h2>کنسول و نتایج اجرا</h2></div><div class="ws-console-actions"><span class="ws-budget" data-ws-budget role="status">سهمیهٔ اجرا —</span><span data-ws-run-state role="status">اجرا نشده</span><button class="ws-control" data-ws-action="apply" disabled>ذخیره فایل‌های خروجی</button></div></div><p class="ws-plan-notice" data-ws-plan-notice role="status" hidden></p><p data-ws-runtime>در حال بررسی اتصال به موتور Python…</p><div class="ws-console-tabs" role="tablist" aria-label="نتایج و ابزارهای اجرا"><button type="button" id="ws-tab-output" role="tab" aria-selected="true" aria-controls="ws-pane-output" data-ws-tab="output">خروجی و خطا</button><button type="button" id="ws-tab-plots" role="tab" aria-selected="false" aria-controls="ws-pane-plots" tabindex="-1" data-ws-tab="plots">نمودارها <span data-ws-plot-count>۰</span></button><button type="button" id="ws-tab-terminal" role="tab" aria-selected="false" aria-controls="ws-pane-terminal" tabindex="-1" data-ws-tab="terminal">ترمینال Python</button></div><section id="ws-pane-output" role="tabpanel" aria-labelledby="ws-tab-output" data-ws-pane="output"><pre class="ws-output" data-ws-output dir="ltr" tabindex="0" aria-label="خروجی استاندارد اجرا"></pre><div class="ws-error-output" data-ws-error-panel hidden><h3>خطا و پیام‌های تشخیصی</h3><pre data-ws-errors dir="ltr" tabindex="0"></pre></div></section><section id="ws-pane-plots" role="tabpanel" aria-labelledby="ws-tab-plots" data-ws-pane="plots" hidden><p class="ws-plots-help">نمودارهای باز Matplotlib و Seaborn در پایان اجرا خودکار نمایش داده می‌شوند. برای نگهداری در پروژه، «ذخیره فایل‌های خروجی» را بزن.</p><div class="ws-plot-grid" data-ws-plots><p class="ws-plots-empty">هنوز نموداری اجرا نشده است؛ با plt.show() یا plt.savefig() شروع کن.</p></div></section><section class="ws-assessment" data-ws-assessment hidden aria-live="polite"><h3 data-ws-assessment-title>نتیجهٔ ارزیابی</h3><ul data-ws-checks></ul></section><div class="ws-terminal" id="ws-pane-terminal" role="tabpanel" aria-labelledby="ws-tab-terminal" data-ws-pane="terminal" hidden data-ws-term><div class="ws-term-head"><div class="ws-term-title"><span class="ws-term-dot" aria-hidden="true"></span><h2>ترمینال Python</h2></div><div class="ws-term-head-actions"><span class="ws-term-badge" data-ws-term-session role="status" aria-live="polite">نشست: ایجاد نشده</span><button type="button" class="ws-term-icon" data-ws-term-connect>اتصال</button><button type="button" class="ws-term-icon" data-ws-term-disconnect disabled>قطع اتصال</button><button type="button" class="ws-term-icon" data-ws-term-clear>پاک‌کردن خروجی</button><button type="button" class="ws-term-icon" data-ws-term-collapse aria-expanded="true" aria-controls="ws-term-body">بستن پنل</button><button type="button" class="ws-term-stop" data-ws-term-stop disabled>■ توقف اجرا</button></div></div><div class="ws-term-locked" data-ws-term-locked hidden><h3>ترمینال در پلن فعلی شما فعال نیست</h3><p data-ws-term-lockedText>ترمینال اختصاصی Python با پلن نقره‌ای به‌صورت محدود و با پلن طلایی و تیتانیومی به‌صورت کامل فعال است.</p><a href="/pricing">مشاهدهٔ پلن‌ها و ارتقا</a></div><p class="ws-term-status" data-ws-term-status role="status" aria-live="polite"></p><div class="ws-term-body" id="ws-term-body" data-ws-term-body><div class="ws-term-meta"><span class="ws-term-meta-item"><span class="ws-term-label">محیط</span><code dir="ltr">/workspace</code></span><span class="ws-term-meta-item"><span class="ws-term-label">وضعیت</span><span data-ws-term-process data-state="idle">آماده</span></span><span class="ws-term-meta-item"><span class="ws-term-label">سهمیه</span><span data-ws-term-quota>—</span></span><span class="ws-term-meta-item"><span class="ws-term-label">زمان</span><span data-ws-term-clock dir="ltr">0.0s</span></span></div><div class="ws-term-viewport"><pre class="ws-term-log" data-ws-term-log dir="ltr" tabindex="0" aria-label="خروجی ترمینال، جهت چپ به راست"></pre><button type="button" class="ws-term-jump" data-ws-term-jump hidden>↓ رفتن به انتهای خروجی</button></div><form class="ws-term-form" data-ws-term-form><span class="ws-term-prompt" aria-hidden="true" dir="ltr"><span data-ws-term-path>/workspace</span><b>$</b></span><label class="sr-only" for="ws-command">فرمان ترمینال</label><input id="ws-command" data-ws-command dir="ltr" maxlength="2000" autocomplete="off" autocapitalize="off" spellcheck="false" autocorrect="off" placeholder="python main.py" aria-describedby="ws-terminal-help" disabled><button type="submit" data-ws-term-submit disabled>اجرا</button></form><p class="ws-term-help" id="ws-terminal-help">فرمان‌ها داخل Runtime ایزوله و از ریشهٔ پروژه اجرا می‌شوند؛ دسترسی به سیستم‌عامل سرور وجود ندارد. برای راهنما <code dir="ltr">help</code> را بزن.</p></div><div class="ws-term-resize" data-ws-term-resize role="separator" aria-orientation="horizontal" aria-label="تغییر اندازهٔ پنل ترمینال" tabindex="0"></div></div></section><details class="panel-card"><summary>حذف پروژه</summary><p>حذف به سطل بازیافت منتقل می‌کند؛ بازیابی از فهرست پروژه‌ها ممکن است.</p><button data-ws-action="delete" disabled>انتقال پروژه به سطل بازیافت</button></details></main>';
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
