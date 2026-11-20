<?php
declare(strict_types=1);
require_once __DIR__.'/app.php';
require_once __DIR__.'/workspace_views.php';
require_once __DIR__.'/darycheh_views.php';
require_once __DIR__.'/design_system_views.php';

function route(): void {
    global $path,$me,$plan;
    if ($path==='payment/continue') payment_resume();
    if (seo_route($path)) return;
    if ($path==='dashboard/darycheh-manage') {
        require_admin(); head_page('مدیریت سناریوهای دریچه','',true); notice(); dr_admin_page(); foot_page(true); return;
    }
    // A specimen sheet for the design system. Administrator-only: it shows
    // component states, not product data, and never reaches a learner.
    if ($path==='dashboard/design-system') {
        require_admin();
        head_page('سیستم طراحی','بازبینی زندهٔ اجزای رابط',true);
        echo '<link rel="stylesheet" href="/assets/design-system-demo.css?v=1"><script src="/assets/design-system.js?v=1" defer></script>';
        notice();
        echo '<main class="panel-content nv-ds" data-ds-page><nav class="nv-ds__outline" data-ds-outline aria-label="فهرست بخش‌ها"></nav><div class="nv-stack">';
        ds_showcase();
        echo '</div></main>';
        foot_page(true);
        return;
    }
    if (in_array($path,['darycheh/state','darycheh/progress'],true)) dr_api($path);
    if ($path==='dashboard/darycheh' || preg_match('~^dashboard/darycheh/([1-9][0-9]*)$~D',$path,$darychehMatch)) {
        $u=require_user();
        if (!entitlement_can_darycheh($u)) {
            head_page('دریچه','این بخش از پلن نقره‌ای به بالا در دسترس است.',true); notice();
            echo '<main class="panel-content"><div class="empty-state"><span class="eyebrow">دسترسی محدود</span><h1>دریچه برای پلن شما فعال نیست</h1><p>دریچه از پلن نقره‌ای به بالا در دسترس است. برای استفاده از این بخش، پلن خود را ارتقا دهید.</p><div class="hero-actions">';
            linkto('pricing','مشاهدهٔ پلن‌ها ←','btn btn-primary'); linkto('dashboard/subscription','وضعیت اشتراک من','btn btn-outline');
            echo '</div></div></main>'; foot_page(true); return;
        }
        head_page('دریچه','تمرین تصمیم‌گیری و حل مسئله',true); notice();
        dr_page($u,isset($darychehMatch[1])?(int)$darychehMatch[1]:null); foot_page(true); return;
    }
    if ($path==='payment/zarinpal/callback') payment_callback();
    if (preg_match('~^payment/sandbox/(S[a-f0-9]{34})$~D',$path,$sandboxMatch)) { payment_sandbox_page($sandboxMatch[1]); return; }
    if ($path==='dashboard/payment-history') { $u=require_user(); head_page('تاریخچه پرداخت','',true); notice(); echo '<main class="panel-content">'; payment_history($u); echo '</main>'; foot_page(true); return; }
    if ($path==='workspace/usage') { ws_usage_endpoint(require_user()); }
    if (in_array($path,['workspace/project-solution','workspace/data','workspace/download','workspace/run-state','workspace/runtime','workspace/datasets-search','workspace/datasets-detail','workspace/datasets-state','workspace/versions','workspace/version','workspace/version-compare'],true)) ws_get($path);
    if ($path==='dashboard/workspace' || preg_match('~^dashboard/workspace/([1-9][0-9]*)$~D',$path,$workspaceMatch)) {
        $u=require_user(); $workspaceId=isset($workspaceMatch[1])?(int)$workspaceMatch[1]:0;
        if ($workspaceId) ws_owned((int)$u['id'],$workspaceId);
        head_page('میزکار پایتون','',true);
        if ($workspaceId) { notice(); ws_editor($u,$workspaceId); }
        else { echo '<main class="panel-content">'; notice(); ws_index($u); echo '</main>'; }
        foot_page(true); return;
    }
    if ($path==='dashboard/workspace-templates') {
        require_admin(); head_page('مدیریت تمرین‌های پایتون','',true); notice(); ws_admin(); foot_page(true); return;
    }
    $public=[''=>'home','courses'=>'courses','course'=>'course','projects'=>'projects','project'=>'project','pricing'=>'pricing','about'=>'about','contact'=>'contact','community'=>'community','login'=>'login','verify'=>'verify'];
    if ($path==='' ) { head_page('یادگیری پایتون و هوش مصنوعی با پروژهٔ واقعی','Noventix؛ میزکار کد آنلاین، دوره‌های پروژه‌محور پایتون و هوش مصنوعی و مسیر یادگیری گام‌به‌گام به زبان فارسی. بدون نصب، مستقیم در مرورگر شروع کن.',false,true); notice(); page_landing(); foot_page(); return; }
    if ($path==='landing') { header('Location: '.url(''),true,301); return; }
    if ($path==='cart') { head_page('سبد خرید','سبد خرید دوره‌های آموزشی و پلن‌های Noventix.'); notice(); cart_page(); foot_page(); return; }
    if ($path==='courses') { header('Location: '.url('articles'),true,301); return; }
    if ($path==='articles') { page_articles(); return; }
    if (preg_match('~^articles/([a-z0-9-]+)$~D',$path,$articleMatch)) {
        $article=article_entry($articleMatch[1]);
        if (!$article) { page_not_found(); return; }
        page_article($article); return;
    }
    if (str_starts_with($path,'course/')) { page_course(trim(substr($path,7))); return; }
    if ($path==='projects') { head_page('پروژه‌ها','پروژه‌های واقعی پایتون، علم داده و هوش مصنوعی برای تبدیل دانش به مهارت.',false,true); notice(); page_projects(); foot_page(); return; }
    if (str_starts_with($path,'project/')) { page_project(substr($path,8)); return; }
    if ($path==='pricing') { head_page('قیمت‌گذاری','پلن‌های یادگیری Noventix؛ مقایسهٔ امکانات، سهمیه و شرایط خرید.'); notice(); page_pricing(); foot_page(); return; }
    if ($path==='about') { head_page('درباره ما','فلسفهٔ آموزشی Noventix: تبدیل تلاش یادگیری به پیشرفت واقعی؛ داستان، مأموریت، روش یادگیری و ارزش‌های ما.',false,true); notice(); page_about(); foot_page(); return; }
    if ($path==='contact') { head_page('تماس با ما','فرم ارسال پیام به تیم پشتیبانی Noventix.'); notice(); page_contact(); foot_page(); return; }
    if ($path==='community') { page_community(); return; }
    if ($path==='help') { head_page('مرکز راهنما','راهنمای شروع حساب، مسیر یادگیری، میزکار کد، انجمن و پشتیبانی Noventix.'); notice(); page_help(); foot_page(); return; }
    if ($path==='terms') { head_page('قوانین و مقررات','شرایط استفاده از سایت، پنل، میزکار کد و انجمن Noventix به زبان ساده.'); notice(); page_terms(); foot_page(); return; }
    if ($path==='privacy') { head_page('حریم خصوصی','نحوه نگهداری و استفاده از اطلاعات شما در Noventix.'); notice(); page_privacy(); foot_page(); return; }
    if ($path==='glossary/suggest') {
        header('Content-Type: application/json; charset=utf-8');
        $query=trim((string)($_GET['q'] ?? ''));
        if (mb_strlen($query)>80) $query=mb_substr($query,0,80);
        try { echo json_encode(['suggestions'=>glossary_suggestions($query)],JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT); }
        catch (Throwable $e) { http_response_code(503); echo json_encode(['error'=>'جست‌وجو موقتاً در دسترس نیست.'],JSON_UNESCAPED_UNICODE); }
        return;
    }
    if ($path==='glossary') {
        $query=trim((string)($_GET['q'] ?? ''));
        if (mb_strlen($query)>80) $query=mb_substr($query,0,80);
        $category=preg_match('/^[a-z0-9-]+$/',(string)($_GET['category'] ?? '')) ? (string)$_GET['category'] : '';
        $letter=preg_match('/^[a-z]$/i',(string)($_GET['letter'] ?? '')) ? strtoupper((string)$_GET['letter']) : '';
        $page=filter_var($_GET['page'] ?? 1,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]) ?: 1;
        $result=glossary_entries($query,$category,$letter,(int)$page);
        $indexable=$query==='' && $category==='' && $letter==='' && (int)$page===1 && user()===null;
        head_page('لغت‌نامهٔ هوش مصنوعی',fa((int)$result['total']).' اصطلاح منتشرشدهٔ هوش مصنوعی، یادگیری ماشین و علم داده با تعریف روشن و مفاهیم مرتبط.',false,$indexable);
        notice(); page_glossary($result,$query,$category,$letter); foot_page(); return;
    }
    if (preg_match('~^glossary/([a-z0-9-]+)$~D',$path,$match)) {
        $entry=glossary_entry($match[1]);
        if (!$entry) { page_not_found(); return; }
        head_page($entry['term_en'].' | لغت‌نامهٔ هوش مصنوعی',$entry['short_definition'],false,true);
        page_glossary_entry($entry); foot_page(); return;
    }
    if ($path==='learners') {
        $query=trim((string)($_GET['q'] ?? ''));
        if (mb_strlen($query)>60) $query=mb_substr($query,0,60);
        $page=filter_var($_GET['page'] ?? 1,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]) ?: 1;
        $directory=learner_directory($query,(int)$page);
        $viewer=user();
        $indexable=$query==='' && (int)$page===1 && $viewer===null;
        head_page('جامعه یادگیرندگان',$query!=='' ? 'اعضای جامعه Noventix با نام '.$query.' و پیشرفت مهارتی ثبت‌شدهٔ آن‌ها.' : 'پروفایل مهارتی اعضای انجمن Noventix؛ پیشرفت واقعی هر یادگیرنده بر اساس پروژه‌های تأییدشده.',false,$indexable);
        notice(); page_learners($directory,$query,(bool)user()); foot_page(); return;
    }
    if ($path==='messages') { $u=require_user(); head_page('پیام‌های من','گفت‌وگوهای مستقیم میان اعضای جامعه Noventix.',true); notice(); page_messages((int)$u['id']); foot_page(); return; }
    if (preg_match('~^messages/([1-9][0-9]*)$~D',$path,$match)) {
        $u=require_user(); head_page('گفت‌وگو','گفت‌وگوی مستقیم با یک عضو جامعه Noventix.',true); notice();
        if (!page_message_thread((int)$u['id'],(int)$match[1])) {
            http_response_code(404);
            echo '<main class="panel-content"><div class="empty-state"><h1>گفت‌وگو پیدا نشد</h1><p>این عضو وجود ندارد یا دیگر در دسترس نیست.</p>'; linkto('messages','بازگشت به پیام‌ها ←','btn btn-primary'); echo '</div></main>';
        }
        foot_page(true); return;
    }
    if (preg_match('~^member/([1-9][0-9]*)$~D',$path,$match)) { page_member((int)$match[1]); return; }
    if ($path==='login' || $path==='register') {
        $next=$_GET['next'] ?? null;
        if ($next==='course/'.FREE_COURSE_SLUG || (is_string($next) && preg_match('~^dashboard/darycheh(?:/[1-9][0-9]*)?$~D',$next)) || in_array($next,['cart','cart/checkout'],true)) $_SESSION['auth_return_to']=$next;
        page_login($path==='register'); return;
    }
    if ($path==='verify') { page_verify(); return; }
    if ($path==='admin-login') { page_admin_login(); return; }
    if (preg_match('~^dashboard/course/([a-z0-9-]+)$~D',$path,$match)) {
        $u=require_user();
        if ($u['phone']===(config_value('ADMIN_PHONE') ?: '') && $u['role']!=='admin') redirect('admin-login');
        $requestedLesson=(string)($_GET['lesson'] ?? '');
        if ($requestedLesson!=='') {
            $requestedLesson=filter_var($requestedLesson,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
            if ($requestedLesson===false || $requestedLesson===null) { http_response_code(404); exit; }
        } else $requestedLesson=null;
        $course=course_workspace((int)$u['id'],$match[1],$requestedLesson);
        // A locked session (previous quiz not passed) falls back to the first open one.
        if ($course && $requestedLesson!==null) {
            foreach ($course['lessons'] as $lesson) {
                if ((int)$lesson['id']===$requestedLesson && !empty($lesson['locked'])) {
                    $open=null;
                    foreach ($course['lessons'] as $candidate) if (empty($candidate['locked'])) { $open=$candidate; break; }
                    if ($open) { flash('برای ورود به این جلسه، ابتدا آزمون جلسهٔ قبل را با موفقیت بگذرانید.','error'); redirect('dashboard/course/'.$match[1].'?lesson='.(int)$open['id']); }
                }
            }
        }
        head_page('فضای یادگیری','',true); notice(); page_course_workspace($course,$requestedLesson===null?'':(string)$requestedLesson); echo '<script src="/assets/exam.js?v=1" defer></script>'; foot_page(true);
        return;
    }
    if (preg_match('~^progress/lesson/([1-9][0-9]*)$~D',$path,$match)) {
        $u=user();
        if (!$u || trim($u['name'])==='') progress_response(401,['error'=>'برای مشاهده پیشرفت وارد شوید.']);
        lesson_progress_for_user($u,$match[1]);
    }
    if (preg_match('~^dashboard/(users|users-new|courses|catalog|subscriptions|messages|analytics|payments|announcements|content|glossary|glossary/new|glossary/edit)$~D',$path)) require_admin();
    if ($path==='dashboard' || str_starts_with($path,'dashboard/')) {
        $sub=str_starts_with($path,'dashboard/') ? substr($path,10) : '';
        // An asynchronous navigation asks for the content region only. It goes
        // through exactly the same checks as a full page; the only difference is
        // how a refusal is reported, so the client can fall back safely.
        if (panel_partial_request()) {
            $u=user();
            if (!$u || trim($u['name'])==='') {
                http_response_code(401);
                header('X-Noventix-Login: '.rawurlencode(url('login?next='.rawurlencode($path))));
                return;
            }
            if ($u['phone']===(config_value('ADMIN_PHONE') ?: '') && $u['role']!=='admin') { panel_partial_refuse('admin-login'); return; }
            if ($u['role']==='admin' || !in_array($sub,PANEL_SPA_SECTIONS,true)) { panel_partial_refuse($path); return; }
            if (!COMMERCE_ENABLED && in_array($path,['dashboard/subscription','dashboard/subscriptions','dashboard/payments'],true)) { panel_partial_refuse($path); return; }
            panel_partial($sub);
            return;
        }
        $u=require_user();
        if ($u['phone']===(config_value('ADMIN_PHONE') ?: '') && $u['role']!=='admin') redirect('admin-login');
        $allowed=['profile','learning','projects','community','nova','subscription','users','users-new','courses','catalog','subscriptions','messages','analytics','challenges','payments','support','announcements','gamification','activity','content','settings','glossary','glossary/new','glossary/edit'];
        if (str_starts_with($path,'dashboard/') && !in_array(substr($path,10),$allowed,true)) { page_not_found(); return; }
        if (!COMMERCE_ENABLED && in_array($path,['dashboard/subscription','dashboard/subscriptions','dashboard/payments'],true)) {
            head_page('یادگیری رایگان','',true); notice(); commerce_paused(); foot_page(true); return;
        }
        head_page('پنل', '', true); notice(); panel($sub); foot_page(true); return;
    }
    page_not_found();
}

function page_courses(array $courses): void {
    echo '<main><section class="page-hero container"><span class="eyebrow">مسیر یادگیری</span><h1>قدم‌به‌قدم تا توانایی ساختن</h1><p>هر مقاله یک مفهوم کاربردی را با تمرین واقعی ترکیب می‌کند؛ از پایتون تا یادگیری عمیق.</p></section><section class="section container">'; course_cards($courses); echo '</section></main>';
}
function course_start_action(array $course,?array $me,bool $enrolled,string $class): void {
    if (!$me || trim($me['name'])==='') { linkto('login','برای شروع وارد شوید ←',$class); return; }
    if ($enrolled) { linkto('dashboard/course/'.$course['slug'],'ورود به فضای یادگیری ←',$class); return; }
    if (!can_course($course['slug'],plan_for($me))) {
        // A paid course is bought on its own, independent of any plan.
        $price=course_product_price($course);
        form_start('cart/add');
        echo '<input type="hidden" name="key" value="'.h('course:'.$course['slug']).'"><button class="'.h($class).'">افزودن به سبد خرید · '.money($price).'</button></form>';
        return;
    }
    form_start('courses/enroll');
    echo '<input type="hidden" name="slug" value="'.h($course['slug']).'"><button class="'.h($class).'">شروع یادگیری دوره ←</button></form>';
}
function page_course(string $slug): void {
    global $me;
    $course=q("SELECT id,slug,title,description,estimated_duration_minutes FROM courses WHERE slug=? AND status='published'",[$slug])->fetch();
    if (!$course) { page_not_found(); return; }
    if ($slug===FREE_COURSE_SLUG) { page_free_course($course); return; }
    $lessons=q("SELECT title,position,duration_minutes,status FROM lessons WHERE course_id=? AND status='published' ORDER BY position ASC",[$course['id']])->fetchAll();
    $duration=$course['estimated_duration_minutes'];
    if ($duration===null) {
        $lessonDurations=array_column($lessons,'duration_minutes');
        $duration=$lessonDurations && !in_array(null,$lessonDurations,true) ? array_sum($lessonDurations) : null;
    }
    $durationLabel=$duration===null ? 'مدت ثبت نشده' : fa((int)$duration).' دقیقه';
    $enrolled=$me && trim($me['name'])!=='' && (bool)q('SELECT 1 FROM enrollments WHERE user_id=? AND course_slug=?',[$me['id'],$course['slug']])->fetchColumn();
    $owned=$enrolled || ($me && entitlement_can_course($me,$course['slug']));
    head_page($course['title'],$course['description']); notice(); echo '<main class="course-overview"><section class="course-overview-hero"><div class="container narrow-container"><span class="eyebrow">مسیر یادگیری · دوره</span><h1>'.h($course['title']).'</h1><p class="lead">'.h($course['description']).'</p><div class="article-meta"><span>'.$durationLabel.'</span><span>'.fa(count($lessons)).' جلسه</span><span>'.($owned?'دسترسی فعال':'دورهٔ پولی').'</span><span>یادگیری پروژه‌محور</span></div><div class="course-hero-actions">'; course_start_action($course,$me,$enrolled,'btn btn-primary'); echo '</div></div></section><section class="section container narrow-container"><div class="course-overview-grid"><div><span class="eyebrow">برای چه کسی؟</span><h2>شروعی روشن برای ساختن با AI</h2><p class="muted">برای مبتدی‌هایی که می‌خواهند مفاهیم هوش مصنوعی را با یک مسیر عملی و قابل فهم یاد بگیرند.</p></div><div class="course-audience-list"><span>مبتدی و علاقه‌مند به AI</span><span>یادگیری همراه با پروژه</span><span>حرکت از مفهوم به اجرا</span></div></div></section><section class="section alt-section"><div class="container"><div class="section-header"><span class="eyebrow">خروجی دوره</span><h2>چه چیزهایی یاد می‌گیری؟</h2></div><div class="features-grid course-benefits"><article class="feature"><h3>مفاهیم پایه AI</h3><p>درک اصولی مفاهیم مهم بدون پیچیده‌گویی.</p></article><article class="feature"><h3>روند ساخت پروژه</h3><p>آشنایی با مسیر تبدیل ایده به یک نمونه عملی.</p></article><article class="feature"><h3>تمرین واقعی</h3><p>یادگیری با مثال‌هایی که به ساختن کمک می‌کنند.</p></article><article class="feature"><h3>حرکت به اجرا</h3><p>اتصال دانسته‌ها به یک تجربه قابل ارائه.</p></article></div></div></section><section class="section container narrow-container"><div class="section-header"><span class="eyebrow">Curriculum</span><h2>مسیر جلسات</h2><p>جلسه‌ها از محتوای منتشرشدهٔ همین Course ساخته می‌شوند.</p></div>';
    if (!$lessons) echo '<div class="empty-state">هنوز جلسه‌ای برای این دوره منتشر نشده است.</div>';
    else { echo '<div class="lesson-list">'; foreach ($lessons as $lesson) { echo '<article class="lesson-card"><div class="lesson-number">'.fa((int)$lesson['position']).'</div><div><div class="meta-row"><span class="pill">منتشرشده</span><span>'.($lesson['duration_minutes']===null?'مدت ثبت نشده':fa((int)$lesson['duration_minutes']).' دقیقه').'</span></div><h3>'.h($lesson['title']).'</h3></div></article>'; } echo '</div>'; }
    echo '<div class="cta-panel course-final-cta"><span class="eyebrow">قدم بعدی</span><h2>آماده‌ای شروع کنی؟</h2><p>'.($owned?'از اولین جلسه شروع کن و قدم‌به‌قدم جلو برو.':'دوره را به سبد خرید اضافه کن و پس از پرداخت، به همهٔ جلسه‌ها دسترسی پیدا کن.').'</p>'; course_start_action($course,$me,$enrolled,'btn btn-light'); echo '</div></section></main>'; foot_page();
}
// The projects catalogue. Every card sits in the markup for every filter, so
// the page still works without JavaScript; projects.js only adds the live
// count, the empty state and the entrance animation on top of it.
function page_projects(): void {
    global $me;
    $levels=[]; $topics=[];
    foreach (PROJECTS as $i=>$p) { $levels[$p['level']]=($levels[$p['level']] ?? 0)+1; $topics[$p['topic']]=($topics[$p['topic']] ?? 0)+1; }
    // Personal counts come from the learner's own rows; nothing is estimated.
    $done=[]; $open=[];
    if ($me) {
        foreach (q('SELECT learning_key FROM project_completions WHERE user_id=?',[(int)$me['id']])->fetchAll() as $r) $done[$r['learning_key']]=true;
        foreach (q('SELECT p.catalog_index,w.project_id FROM project_workspaces w JOIN projects p ON p.id=w.project_id WHERE p.user_id=? AND w.deleted_at IS NULL',[(int)$me['id']])->fetchAll() as $r) if (!isset($done[PROJECTS[$r['catalog_index']-100]['key'] ?? ''])) $open[(int)$r['catalog_index']]=(int)$r['project_id'];
    }
    $stats=$me
        ? [['کل پروژه‌ها',count(PROJECTS),'total'],['تکمیل‌شده',count($done),'done'],['در حال انجام',count($open),'open'],['شروع‌نشده',max(0,count(PROJECTS)-count($done)-count($open)),'new']]
        : [['کل پروژه‌ها',count(PROJECTS),'total'],['تمرین پایتون',$topics['Python'] ?? 0,'python'],['پروژهٔ یادگیری ماشین',$topics['Machine Learning'] ?? 0,'ml'],['گام‌های عملی',array_sum(array_map(fn(array $p): int=>count($p['steps']),PROJECTS)),'steps']];
    // The current filter is read from the URL so a shared link opens the same
    // view, and every card that does not match is rendered hidden. The script
    // then only re-filters without a reload.
    $topic=(string)($_GET['topic'] ?? ''); if (!isset($topics[$topic])) $topic='';
    $level=(string)($_GET['level'] ?? ''); if (!isset($levels[$level])) $level='';
    $query=trim((string)($_GET['q'] ?? ''));
    $needle=function_exists('mb_strtolower') ? mb_strtolower($query) : strtolower($query);
    $matches=function (array $p) use ($topic,$level,$needle): bool {
        if ($topic!=='' && $p['topic']!==$topic) return false;
        if ($level!=='' && $p['level']!==$level) return false;
        if ($needle==='') return true;
        $hay=($p['title'].' '.$p['skills'].' '.$p['description'].' '.$p['topic'].' '.$p['level']);
        return str_contains(function_exists('mb_strtolower') ? mb_strtolower($hay) : strtolower($hay), $needle);
    };
    $visible=0; foreach (PROJECTS as $p) if ($matches($p)) $visible++;
    $covers=project_covers();
    echo '<main class="projects-page"><section class="page-hero container projects-hero"><span class="eyebrow">پروژه‌ها</span><h1>یادگیری با ساختن، نه فقط خواندن</h1><p>'.fa(count(PROJECTS)).' پروژه؛ از ۲۴ تمرین پایتون مقدماتی تا یادگیری ماشین، با پیش‌نیاز، ورودی، خروجی و ارزیابی واقعی.</p>';
    linkto('articles/python-basics-hello','اولین بار است پایتون می‌نویسید؟ از این‌جا شروع کنید','btn btn-primary');
    echo '</section><section class="section container" data-projects>';
    echo '<div class="projects-stats" aria-label="'.($me?'وضعیت پروژه‌های من':'آمار کاتالوگ پروژه‌ها').'">';
    foreach ($stats as [$label,$value,$kind]) echo '<div class="projects-stat is-'.$kind.'"><span class="projects-stat__icon" aria-hidden="true">'.(['total'=>'◈','done'=>'✓','open'=>'▸','new'=>'◇','python'=>'⌘','ml'=>'✳','steps'=>'⟶'][$kind] ?? '◆').'</span><span class="projects-stat__label">'.h($label).'</span><strong class="projects-stat__value" data-count="'.(int)$value.'">'.fa((int)$value).'</strong></div>';
    echo '</div>';
    echo '<form class="projects-filters" method="get" action="/projects#projects-grid" role="search" aria-label="جست‌وجو و فیلتر پروژه‌ها"><input type="hidden" name="topic" value="'.h($topic).'"><input type="hidden" name="level" value="'.h($level).'"><div class="projects-filters__search"><label class="sr-only" for="projects-search">جست‌وجو در پروژه‌ها</label><input id="projects-search" class="projects-filters__input" type="search" name="q" value="'.h((string)($_GET['q'] ?? '')).'" placeholder="نام پروژه یا مهارت…" autocomplete="off" aria-describedby="projects-filter-status"><button class="btn btn-outline btn-small" type="submit">جست‌وجو</button></div><div class="projects-filters__row" role="group" aria-label="فیلتر موضوع"><span class="projects-filters__label">موضوع</span>';
    echo '<button type="submit" class="projects-chip'.($topic===''?' is-active':'').'" name="topic" value="" data-filter="topic" data-value="" aria-pressed="'.($topic===''?'true':'false').'">همه موضوع‌ها</button>';
    foreach ($topics as $name=>$count) echo '<button type="submit" class="projects-chip'.($topic===$name?' is-active':'').'" name="topic" value="'.h($name).'" data-filter="topic" data-value="'.h($name).'" aria-pressed="'.($topic===$name?'true':'false').'"><span dir="ltr">'.h($name).'</span><span class="projects-chip__count">'.fa($count).'</span></button>';
    echo '</div><div class="projects-filters__row" role="group" aria-label="فیلتر سطح"><span class="projects-filters__label">سطح</span><button type="submit" class="projects-chip'.($level===''?' is-active':'').'" name="level" value="" data-filter="level" data-value="" aria-pressed="'.($level===''?'true':'false').'">همه سطوح</button>';
    foreach ($levels as $name=>$count) echo '<button type="submit" class="projects-chip'.($level===$name?' is-active':'').'" name="level" value="'.h($name).'" data-filter="level" data-value="'.h($name).'" aria-pressed="'.($level===$name?'true':'false').'">'.h($name).'<span class="projects-chip__count">'.fa($count).'</span></button>';
    echo '</div><p class="projects-filter-status" id="projects-filter-status" role="status" data-projects-status>'.($visible===count(PROJECTS) ? fa($visible).' پروژه در کاتالوگ.' : fa($visible).' پروژه از '.fa(count(PROJECTS)).' با این فیلتر نمایش داده می‌شود.').'</p></form>';
    echo '<div class="project-grid" id="projects-grid">';
    foreach (PROJECTS as $i=>$p) echo project_catalog_card($i,$p,$covers[$i] ?? null,isset($done[$p['key']]),isset($open[100+$i]),$open[100+$i] ?? null,!$matches($p));
    echo '</div><div class="empty-state projects-empty" data-projects-empty'.($visible?' hidden':'').'><h2>پروژه‌ای با این فیلتر پیدا نشد.</h2><p>فیلترها را پاک کن یا همهٔ '.fa(count(PROJECTS)).' پروژه را ببین.</p><a class="btn btn-outline" href="'.h(url('projects')).'" data-projects-reset>پاک‌کردن فیلترها</a></div>';
    echo '</section><script src="/assets/projects.js?v=1" defer></script></main>';
}
function page_project(string $index): void {
    $i=filter_var($index,FILTER_VALIDATE_INT);
    if ($i===false || !isset(PROJECTS[$i])) { page_not_found(); return; }
    lp_page($i);
}
function page_pricing(): void {
    $paid=array_filter(PLANS,static fn(array $p): bool=>$p['price']>0);
    echo '<main><section class="pricing-hero"><div class="container"><span class="eyebrow">پلن‌های Noventix</span><h1>برای هر هدف، یک مسیر رشد</h1><p>از اولین قدم در برنامه‌نویسی تا ساختن پروژه‌های جدی؛ مسیرت را با تمرکز، تمرین و هدف روشن انتخاب کن.</p><div class="pricing-hero-facts"><span>یادگیری هدفمند</span><span>نگاه پروژه‌محور</span><span>رشد مهارت‌های کاربردی</span></div></div></section>';
    echo '<section class="section container" aria-labelledby="plans-heading"><div class="section-header"><span class="eyebrow">مسیر خودت را انتخاب کن</span><h2 id="plans-heading">یک قدم نزدیک‌تر به حرفه‌ای شدن</h2><p>هر پلن دسترسی به بخشی از محتوای منتشرشده را باز می‌کند. اشتراک ۳۰ روزه است و پس از تأیید پرداخت فعال می‌شود.</p></div>';
    echo '<div class="pricing-plans">';
    foreach ($paid as $key=>$p) {
        $featured=$key==='gold';
        echo '<article class="pricing-plan'.($featured?' is-featured':'').'">';
        if ($featured) echo '<span class="pricing-plan-flag">پیشنهاد ما</span>';
        echo '<header class="pricing-plan-head"><h3>'.h($p['name']).'</h3><span class="pricing-plan-tag">'.h($p['tag']).'</span></header><p class="pricing-plan-summary">'.h($p['summary']).'</p><div class="pricing-plan-price">'.money((int)$p['price']).'<small>/ ۳۰ روز</small></div><ul class="pricing-plan-features">';
        foreach ($p['features'] as $feature) echo '<li>'.h($feature).'</li>';
        echo '</ul>';
        if (plan_is_available($key)) plan_purchase_button($key,'btn '.($featured?'btn-primary':'btn-outline').' full');
        else { echo '<div class="pricing-plan-foot"><span>اشتراک ۳۰ روزه</span>'; linkto('dashboard/subscription','مشاهدهٔ وضعیت اشتراک','inline-link'); echo '</div>'; }
        echo '</article>';
    }
    echo '</div></section>';
    echo '<section id="plan-features" class="section container" aria-labelledby="plan-features-title"><div class="section-header"><span class="eyebrow">امکانات پلن‌ها</span><h2 id="plan-features-title">جزئیات هر مسیر در یک نگاه</h2></div><div class="plan-comparison-shell"><div class="plan-comparison-scroll" role="region" tabindex="0" aria-label="جدول مقایسهٔ امکانات پلن‌ها"><table class="plan-comparison-table"><caption>مقایسهٔ امکانات پلن‌های Noventix</caption><thead><tr><th scope="col">امکانات</th>';
    foreach ($paid as $p) echo '<th scope="col">'.h($p['name']).'</th>';
    echo '</tr></thead><tbody>';
    // Rows come from COMPARISON_GROUPS so a quota can never disagree with its
    // plan card. The free column is dropped because the free plan is not sold.
    foreach (COMPARISON_GROUPS as $group=>$rows) {
        echo '<tr class="plan-comparison-group"><th scope="rowgroup" colspan="'.(count($paid)+1).'">'.h($group).'</th></tr>';
        foreach ($rows as $label) { echo '<tr><th scope="row">'.h($label).'</th>'; foreach (array_slice(COMPARISON[$label],1) as $value) echo '<td>'.h($value).'</td>'; echo '</tr>'; }
    }
    echo '</tbody></table></div></div></section>';
    echo '<section class="section container"><div class="pricing-terms"><div class="section-header"><span class="eyebrow">شرایط پرداخت</span><h2>پیش از خرید بدان</h2></div><div class="pricing-terms-grid">';
    foreach ([
        ['مدت اشتراک','هر پرداخت یک دورهٔ ۳۰ روزه فعال می‌کند.'],
        ['تمدید','تمدید همان پلن به زمان باقی‌مانده اضافه می‌شود.'],
        ['تغییر پلن','پلن جدید از همان روز شروع می‌شود.'],
        ['فعال‌سازی','دسترسی فقط پس از تأیید پرداخت باز می‌شود.'],
        ['پایان دوره','با پایان اشتراک، حساب و پروژه‌ها حذف نمی‌شوند.'],
    ] as [$title,$text]) echo '<article class="pricing-term"><h3>'.h($title).'</h3><p>'.h($text).'</p></article>';
    echo '</div></div><div class="pricing-start"><div><h2>پلن مناسب مسیرت را انتخاب کن</h2><p>هر پلن دسترسی به دوره‌ها، پروژه‌ها و امکانات میزکار را باز می‌کند؛ با یک پلن شروع کن و مسیرت را هدفمند ادامه بده.</p></div>'; linkto('register','ساخت حساب و شروع ←','btn btn-primary'); echo '</div></section></main>';
}
// A small geometric mark for each credibility metric; decorative only.
function ab_metric_icon(): string {
    return '<svg class="ab-metric__icon" viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="M12 3l7 4v10l-7 4-7-4V7z" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linejoin="round"/><path d="M12 3v18M5 7l7 4 7-4" fill="none" stroke="currentColor" stroke-width="1.2" stroke-opacity=".55"/></svg>';
}
function page_about(): void {
    // Only numbers the platform can actually prove: published courses, the
    // project catalogue, published glossary terms and verified members.
    $courseCount=count(published_courses());
    $projectCount=count(PROJECTS);
    $termCount=(int)q("SELECT COUNT(*) FROM glossary_terms WHERE publication_status='published'")->fetchColumn();
    $memberCount=(int)q('SELECT COUNT(*) FROM users WHERE '.member_phone_condition())->fetchColumn();

    echo '<main class="ab">';

    // 01 — Hero. The official slogan is the headline, verbatim.
    $abFloat='<div class="ab-float" aria-hidden="true"><span class="ab-float__chip">import pandas as pd</span><span class="ab-float__chip">model.fit(X, y)</span><span class="ab-float__chip">accuracy = 0.94</span></div>';
    echo '<header class="ab-hero">'.$abFloat.'<div class="ab-wrap"><div class="ab-hero__grid"><div class="ab-hero__copy"><span class="ab-eyebrow">دربارهٔ Noventix</span><h1 class="ab-hero__title">ما دنبال پیشرفتیم،<br><em>نه فقط بیهوده تلاش کردن.</em></h1><p class="ab-hero__lede">Noventix برای کسانی ساخته شده که نمی‌خواهند وقتشان صرف تماشا و مرور شود. اینجا یادگیری تا جایی پیش می‌رود که بتوانی مسئله را خودت حل کنی، پروژه بسازی و نتیجه‌اش را نشان بدهی.</p><div class="ab-hero__actions">';
    linkto('course/'.FREE_COURSE_SLUG,'دیدن دوره‌ها ←','ab-btn ab-btn--primary');
    linkto('projects','دیدن پروژه‌ها','ab-btn ab-btn--ghost');
    echo '</div></div><div class="ab-hero__visual"><svg class="ab-figure" viewBox="0 0 240 200" aria-hidden="true" focusable="false"><path class="ab-figure__drift" d="M24 168C70 150 96 120 70 96 44 72 20 96 40 120 60 144 110 150 130 120"/><path class="ab-figure__path" stroke="#6A0DAD" d="M24 168V150H62V122H100V94H138V66H176V38H210"/><circle class="ab-figure__node ab-figure__node--start" cx="24" cy="168" r="4"/><circle class="ab-figure__node" cx="62" cy="150" r="3.4"/><circle class="ab-figure__node" cx="100" cy="122" r="3.4"/><circle class="ab-figure__node" cx="138" cy="94" r="3.4"/><circle class="ab-figure__node" cx="176" cy="66" r="3.4"/><circle class="ab-figure__goal-ring" cx="210" cy="38" r="11"/><circle class="ab-figure__goal" cx="210" cy="38" r="5"/></svg></div></div></div></header>';

    // 02 — Our story: the gap between learning and building. The observation
    // about how courses usually end is pulled out as the section's featured
    // statement, so it reads as the argument the rest of the page answers.
    echo '<section class="ab-section"><div class="ab-wrap"><div class="ab-story"><div class="ab-story__intro"><span class="ab-eyebrow">داستان ما</span><h2 class="ab-title">فاصلهٔ بین یادگیری و ساختن</h2><p class="ab-lede">Noventix از یک مشاهدهٔ ساده شروع شد: خیلی‌ها آموزش می‌بینند، اما وقتی باید از صفر چیزی بسازند، نمی‌دانند از کجا شروع کنند.</p></div><div class="ab-story__body"><figure class="ab-story__pull"><blockquote>مسیرهای آموزشی معمولاً با توضیح تمام می‌شوند؛ درست همان‌جا که یادگیرنده باید تصمیم بگیرد، خطا کند و راه‌حل خودش را بسازد. نتیجه این است که دانش هست، اما توانایی اجرا نیست.</blockquote></figure><p>ما این فاصله را با تمرین، پروژه و بازخورد پر می‌کنیم. هر مفهوم باید یک خروجی روشن داشته باشد: یک برنامه، یک تحلیل، یک مدل یا مهارتی که در پروژهٔ بعدی هم به کار بیاید.</p></div></div><ol class="ab-gap"><li><span class="ab-gap__num">۰۱</span><div><h3>تماشا بدون تمرین</h3><p>ویدیو تمام می‌شود و یادگیرنده هیچ کدی ننوشته است؛ آنچه فهمیده، در حافظه می‌ماند نه در مهارت.</p></div></li><li><span class="ab-gap__num">۰۲</span><div><h3>تمرین بدون مسئله</h3><p>تمرین‌های تکراری و بی‌زمینه، توانایی حل مسئلهٔ تازه را نمی‌سازند.</p></div></li><li><span class="ab-gap__num">۰۳</span><div><h3>پیشرفت بدون سنجش</h3><p>وقتی خروجی سنجیده نشود، معلوم نیست کدام بخش را واقعاً یاد گرفته‌ای و کدام را نه.</p></div></li></ol></div></section>';

    // 03 — Mission. The intro copy answers the panel beside it point by point:
    // a clear goal, a real problem, and a measured result.
    echo '<section class="ab-section ab-section--tint"><div class="ab-wrap"><div class="ab-mission"><div class="ab-mission__intro"><span class="ab-eyebrow">مأموریت ما</span><h2 class="ab-title">از فهمیدن تا توانستن</h2><p class="ab-lede">مأموریت Noventix این است که تلاش یادگیری را به پیشرفت قابل اندازه‌گیری تبدیل کند؛ نه فقط گذراندن محتوا.</p><p class="ab-mission__note">این کار سه چیز می‌خواهد که در کنار همین بخش آمده‌اند: هدفی که از ابتدا روشن باشد، مسئله‌ای که واقعی باشد و نتیجه‌ای که بتوان سنجید. اگر یکی از این سه نباشد، یادگیری به حرکت بی‌جهت تبدیل می‌شود.</p></div><div class="ab-mission__panel"><p class="ab-mission__statement">کمک به یادگیرنده برای عبور از فهم نظری و رسیدن به مهارت عملی، با مسیر ساخت‌یافته و اجرای واقعی.</p><ul class="ab-mission__list"><li><strong>هدف روشن</strong>هر درس با یک هدف مشخص و خروجی تعریف‌شده شروع می‌شود؛ از ابتدا می‌دانی قرار است چه چیزی بسازی.</li><li><strong>مسئلهٔ واقعی</strong>هر مفهوم روی یک مسئلهٔ واقعی پیاده می‌شود، نه روی مثالی که بیرون از کلاس به کار نمی‌آید.</li><li><strong>نتیجهٔ سنجیدنی</strong>پیشرفت با آزمون و پروژه سنجیده می‌شود، نه با تعداد ویدیوی دیده‌شده.</li></ul></div></div></div></section>';

    // 04 — Educational philosophy, built around the core belief.
    $principles=[
        ['درک، جای حفظ کردن','مفهوم را باید بتوانی توضیح بدهی و در موقعیت تازه به کار ببری؛ حفظ کردن تعریف، مهارت نیست.'],
        ['اجرا، جای مصرف','دیدن و خواندن شروع کار است. ارزش واقعی وقتی ساخته می‌شود که کد را بنویسی و اجرا کنی.'],
        ['یادگیری با پروژهٔ معنادار','هر پروژه یک مسئلهٔ مشخص دارد و نتیجه‌اش قابل بررسی است؛ نه تمرین بی‌هدف.'],
        ['استقلال در حل مسئله','هدف نهایی این است که بدون راهنمای قدم‌به‌قدم، خودت مسئله را بشکافی و راه‌حل بسازی.'],
        ['بهبود مستمر و آزمایش','خروجی اول همیشه بهترین نیست؛ ارزیابی، اصلاح و آزمایش دوباره بخشی از مسیر است.'],
        ['پیشرفت قابل اندازه‌گیری','هر مرحله یک خروجی دارد که می‌شود بررسی‌اش کرد؛ پیشرفت را با نتیجه می‌سنجیم، نه با زمان صرف‌شده.'],
    ];
    echo '<section class="ab-section"><div class="ab-wrap"><div class="ab-head ab-head--center"><span class="ab-eyebrow">فلسفهٔ آموزشی</span><h2 class="ab-title">باور مرکزی ما</h2></div><p class="ab-belief">هر تلاشی ارزشمند نیست، تلاشی ارزشمند است که تو را جلوتر ببرد، چون هدف فقط حرکت کردن نیست، جلو رفتن است!</p><ol class="ab-principles">';
    foreach ($principles as $i=>[$title,$text]) echo '<li class="ab-card"><span class="ab-principles__num" aria-hidden="true">'.fa(str_pad((string)($i+1),2,'0',STR_PAD_LEFT)).'</span><div><h3>'.h($title).'</h3><p>'.h($text).'</p></div></li>';
    echo '</ol></div></section>';

    // 05 — Learning methodology: five stages, one path.
    $stages=[
        ['بفهم','مفاهیم پایه را می‌فهمی و می‌دانی هر ابزار برای چه کاری ساخته شده است.'],
        ['کاوش کن','با ابزارها و کتابخانه‌های مرتبط کار می‌کنی تا گزینه‌های واقعی را بشناسی.'],
        ['تحلیل کن','مسئله را به بخش‌های کوچک می‌شکنی و مشخص می‌کنی دقیقاً چه چیزی باید حل شود.'],
        ['بساز','راه‌حل را پیاده می‌کنی و پروژه‌ای می‌سازی که خروجی‌اش قابل بررسی است.'],
        ['بهتر کن','نتیجه را ارزیابی، اصلاح و بهینه می‌کنی تا توانایی مستقل‌ات شکل بگیرد.'],
    ];
    echo '<section class="ab-section ab-section--tint"><div class="ab-wrap ab-wrap--wide"><div class="ab-head ab-head--center"><span class="ab-eyebrow">روش یادگیری</span><h2 class="ab-title">مسیر یادگیری، مرحله به مرحله</h2><p class="ab-lede">هر مرحله یک خروجی مشخص دارد و مرحلهٔ بعد روی آن ساخته می‌شود.</p></div><ol class="ab-flow">';
    foreach ($stages as $i=>[$title,$text]) echo '<li class="ab-flow__step ab-card"><span class="ab-flow__num" aria-hidden="true">'.fa((string)($i+1)).'</span><h3>'.h($title).'</h3><p>'.h($text).'</p></li>';
    echo '</ol></div></section>';

    // 06 — Core values.
    $values=[
        ['کیفیت، نه کمیت','یک درس دقیق و کاربردی بهتر از ده محتوای سطحی است.'],
        ['کنجکاوی فکری','سؤال درست، شروع هر یادگیری واقعی است.'],
        ['نوآوری کاربردی','تکنولوژی وقتی ارزش دارد که مسئله‌ای واقعی را حل کند.'],
        ['شفافیت و صداقت','دربارهٔ سطح محتوا، محدودیت ابزارها و نتیجهٔ قابل انتظار روشن حرف می‌زنیم.'],
        ['رشد مستمر','مسیر یادگیری پایان ندارد؛ هر پروژه یک قدم بعدی است.'],
        ['مسئولیت در آموزش','وعدهٔ غیرواقعی نمی‌دهیم و پیشرفت را با معیار واقعی می‌سنجیم.'],
    ];
    echo '<section class="ab-section"><div class="ab-wrap"><div class="ab-head"><span class="ab-eyebrow">ارزش‌های ما</span><h2 class="ab-title">اصولی که تصمیم‌های ما را می‌سازند</h2></div><ul class="ab-values">';
    foreach ($values as [$title,$text]) echo '<li class="ab-card"><h3>'.h($title).'</h3><p>'.h($text).'</p></li>';
    echo '</ul></div></section>';

    // 07 — Vision.
    echo '<section class="ab-vision"><div class="ab-wrap"><div class="ab-vision__inner"><div><span class="ab-eyebrow">چشم‌انداز</span><h2 class="ab-title ab-title--light">یک اکوسیستم آموزشی ساخت‌یافته</h2><p>هدف بلندمدت Noventix ساختن مسیری است که در آن یادگیرنده بتواند از مفاهیم پایهٔ برنامه‌نویسی تا هوش مصنوعی و تکنولوژی‌های تازه را پیوسته دنبال کند و در هر مرحله چیزی بسازد که به آن تسلط داشته باشد. این مسیر بر پایهٔ تمرین واقعی، ارزیابی روشن و محتوای فارسی بنا شده است.</p></div><ul class="ab-vision__marks"><li>مفاهیم پایهٔ برنامه‌نویسی</li><li>تحلیل داده و یادگیری ماشین</li><li>هوش مصنوعی و ابزارهای تازه</li><li>پروژهٔ واقعی در هر مرحله</li></ul></div></div></section>';

    // 08 — Founder. The portrait is the approved asset supplied for this page;
    // the name is intentionally left to the role until it is confirmed.
    echo '<section class="ab-section"><div class="ab-wrap"><div class="ab-founder"><div class="ab-founder__portrait"><img src="/assets/founder-portrait.webp" alt="پرترهٔ بنیان‌گذار Noventix" width="1080" height="1440" loading="lazy" decoding="async"></div><div class="ab-founder__body"><span class="ab-eyebrow">بنیان‌گذار</span><span class="ab-founder__role">بنیان‌گذار و سرپرست آموزش Noventix</span><h2 class="ab-founder__name">از یک مسئلهٔ شخصی تا یک مسیر آموزشی</h2><p>Noventix از تجربهٔ خود من شکل گرفت: زمان زیادی صرف دیدن آموزش شد، اما وقتی باید چیزی از صفر ساخته می‌شد، مسیر روشن نبود. آن فاصله بین دانستن و ساختن، دلیل اصلی ساخت این پلتفرم است.</p><p>هدف این است که یادگیرنده در پایان هر بخش، چیزی در دست داشته باشد که بتواند نشانش بدهد و روی آن بسازد؛ نه فقط فهرستی از ویدیوهای دیده‌شده.</p><p class="ab-founder__quote">«Noventix را ساختم تا کسی که امروز جای من ایستاده، مسیر روشن‌تری برای رسیدن به توانایی واقعی داشته باشد.»</p></div></div></div></section>';

    // 09 — Progress and credibility, from real platform data only. Each number
    // is printed by the server and counted up from 1 by about.js, so the value
    // is correct even before (or without) the animation.
    $metrics=[
        [$courseCount,'دورهٔ منتشرشده'],
        [$projectCount,'پروژهٔ آموزشی'],
        [$termCount,'اصطلاح در واژه‌نامه'],
        [$memberCount,'عضو تأییدشده'],
    ];
    echo '<section class="ab-section ab-section--tint"><div class="ab-wrap"><div class="ab-head"><span class="ab-eyebrow">وضعیت فعلی</span><h2 class="ab-title">آنچه همین حالا در Noventix هست</h2></div><ul class="ab-metrics">';
    foreach ($metrics as [$value,$label]) echo '<li class="ab-metric">'.ab_metric_icon().'<b class="ab-metric__value" data-count-to="'.(int)$value.'">'.fa($value).'</b><span>'.h($label).'</span></li>';
    echo '</ul></div></section>';

    // 10 — Closing.
    echo '<section class="ab-close"><div class="ab-wrap"><h2 class="ab-close__title">مسیر پیشرفت، از یک قدم واقعی آغاز می‌شود.</h2><p>یک دوره انتخاب کن و اولین پروژه را بساز؛ پیشرفتت را با خروجی واقعی بسنج، نه با ساعتی که صرف تماشا کرده‌ای.</p><div class="ab-close__actions">';
    linkto('course/'.FREE_COURSE_SLUG,'شروع یادگیری ←','ab-btn ab-btn--primary');
    linkto('pricing','مشاهدهٔ پلن‌ها','ab-btn ab-btn--ghost');
    echo '</div></div></section>';

    echo '</main>';
}
function page_contact(): void {
    global $me;

    // Only channels with a real destination are listed. The email card appears
    // only when an official address is configured, so no link is ever invented.
    $supportEmail=trim((string)config_value('CONTACT_EMAIL',''));
    $channels=[];
    if ($supportEmail!=='' && filter_var($supportEmail,FILTER_VALIDATE_EMAIL)) $channels[]=['mail','ایمیل پشتیبانی','mailto:'.$supportEmail,'','پیام خود را با جزئیات بفرستید تا بررسی شود.',false];
    $channels[]=['screen','مرکز پشتیبانی','dashboard/support','پشتیبانی','ثبت درخواست و پیگیری پاسخ‌ها از پنل حساب.',true];
    $channels[]=['community','انجمن یادگیرندگان','community','انجمن','پرسش آموزشی و گفت‌وگو با بقیهٔ یادگیرندگان.',true];

    $socials=[
        ['instagram','Instagram','@noventix.ir','https://instagram.com/noventix.ir','آموزش‌های کوتاه، نکته‌های کاربردی و تازه‌های پلتفرم.'],
        ['bale','Bale','@noventix_ir','https://ble.ir/noventix_ir','کانال رسمی ما در بله برای اطلاع‌رسانی و ارتباط سریع.'],
        ['telegram','Telegram','@noventix_ir','https://t.me/noventix_ir','خبرهای دوره‌ها و مطالب تخصصی در تلگرام.'],
        ['rubika','Rubika','@noventix_ir','https://rubika.ir/noventix_ir','پیگیری تازه‌ها برای کاربران روبیکا.'],
        ['aparat','Aparat','noventix.ir','https://www.aparat.com/noventix.ir','ویدیوهای آموزشی و بخش‌هایی از دوره‌ها.'],
    ];
    $socialIcons=[
        'instagram'=>'<rect x="4" y="4" width="16" height="16" rx="5"/><circle cx="12" cy="12" r="3.6"/><circle cx="17" cy="7" r="1" fill="currentColor" stroke="none"/>',
        'bale'=>'<rect x="3.5" y="5" width="17" height="14" rx="4"/><path d="M8 11.5l2.6 2.6 5.4-5.4"/>',
        'telegram'=>'<path d="M4 11.6l15.2-6.2c.7-.3 1.3.3 1.1 1l-2.6 12c-.2.8-1 1-1.6.5l-3.6-2.8-1.9 1.9c-.3.3-.7.3-1 0l.4-3.3 7-6.3-8.8 5.5-3.8-1.4c-.8-.3-.8-1.1-.4-1.4z" fill="currentColor" stroke="none"/>',
        'rubika'=>'<path d="M12 3.5l7.5 4.3v8.4L12 20.5 4.5 16.2V7.8z"/><path d="M12 8.2l3 4.6h-6z"/>',
        'aparat'=>'<circle cx="12" cy="12" r="8.2"/><path d="M10.2 8.8l5 3.2-5 3.2z"/>',
    ];

    echo '<main class="ct lp">';

    // 01 — Hero
    $ctFloat='<div class="ct-float" aria-hidden="true"><span class="ct-float__chip">print("hello")</span><span class="ct-float__chip">for row in rows:</span><span class="ct-float__chip">return result</span></div>';
    echo '<header class="ct-hero">'.$ctFloat.'<div class="ct-wrap"><div class="ct-hero__grid"><div class="ct-hero__copy"><span class="ct-eyebrow">تماس با ما</span><h1 class="ct-hero__title">ما اینجاییم تا مسیر ارتباط را برایت ساده‌تر کنیم.</h1><p class="ct-hero__lede">اگر سؤالی داری، به راهنمایی نیاز داری یا می‌خواهی با تیم نوونتیکس در ارتباط باشی، خوشحال می‌شویم صدایت را بشنویم.</p><div class="ct-hero__actions"><a class="ct-btn ct-btn--primary" href="#contact-support">ارسال پیام به پشتیبانی</a><a class="ct-btn ct-btn--ghost" href="'.h(url('community')).'">گفت‌وگو در انجمن</a></div></div><div class="ct-hero__visual" aria-hidden="true"><svg class="ct-figure" viewBox="0 0 220 180" focusable="false"><rect class="ct-figure__plate" x="16" y="34" width="150" height="104" rx="12"/><path class="ct-figure__lines" d="M38 62h84M38 84h104M38 106h64"/><circle class="ct-figure__dot" cx="176" cy="46" r="9"/><circle class="ct-figure__ring" cx="176" cy="46" r="19"/><path class="ct-figure__arc" d="M166 116c14-6 24-18 28-32"/><circle class="ct-figure__dot ct-figure__dot--gold" cx="166" cy="116" r="5"/></svg></div></div></div></header>';

    // 02 — Contact channels
    echo '<section class="ct-section"><div class="ct-wrap"><div class="ct-head ct-head--center"><span class="ct-eyebrow">کانال‌های ارتباطی</span><h2 class="ct-title">از کدام مسیر راحت‌تری؟</h2><p class="ct-lede">هر درخواست مسیر مناسب خودش را دارد؛ کانالی را انتخاب کن که سریع‌تر به جواب می‌رسی.</p></div><ul class="ct-channels">';
    foreach ($channels as $index=>[$icon,$title,$href,$handle,$desc,$internal]) {
        $attrs=$internal ? '' : ' target="_blank" rel="noopener noreferrer"';
        echo '<li class="ct-channel"><a class="ct-channel__link" href="'.h($internal?url($href):$href).'"'.$attrs.'><span class="ct-channel__body"><span class="ct-channel__kicker" aria-hidden="true">'.fa($index+1).' / '.h($title).'</span><strong>'.h($title).'</strong>'.($handle!==''?'<span class="ct-channel__handle" dir="ltr">'.h($handle).'</span>':'').'<span class="ct-channel__desc">'.h($desc).'</span></span><span class="ct-channel__panel" aria-hidden="true"><span class="ct-channel__icon">'.ct_icon($icon,26).'</span><span class="ct-channel__go">انتخاب این مسیر ‹</span></span></a></li>';
    }
    echo '</ul></div></section>';

    // 03 — Support centre: the same "how can we help" form the landing page
    // used to carry, now the centrepiece of this page.
    $prefillName=$me ? trim((string)$me['name']) : '';
    $prefillPhone=$me ? (string)$me['phone'] : '';
    echo '<section class="ct-section ct-section--tint" id="contact-support"><div class="ct-wrap"><div class="lp-ask">';
    echo '<div class="lp-ask__head"><span class="lp__eyebrow">مرکز پشتیبانی</span><h2 class="lp-ask__title" id="lp-ask-title">چطور می‌توانیم کمکت کنیم؟</h2></div>';
    echo '<div class="lp-ask__grid"><div class="lp-ask__form">';
    echo '<form action="'.h(url('contact/send')).'" method="post" class="lp-ask__fields" data-lp-ask><input type="hidden" name="csrf" value="'.h(csrf()).'">';
    echo '<div class="lp-ask__field"><label for="lp-ask-name">نام و نام خانوادگی</label><input id="lp-ask-name" name="name" autocomplete="name" required minlength="2" maxlength="100" value="'.h($prefillName).'" placeholder="مثلاً سارا محمدی"></div>';
    echo '<div class="lp-ask__field"><label for="lp-ask-phone">شمارهٔ موبایل</label><input id="lp-ask-phone" name="phone" type="tel" dir="ltr" inputmode="tel" autocomplete="tel" required maxlength="15" value="'.h($prefillPhone).'" placeholder="09123456789"></div>';
    echo '<div class="lp-ask__field"><label for="lp-ask-category">دستهٔ درخواست</label><select id="lp-ask-category" name="category" required><option value="">یک گزینه انتخاب کن</option>';
    foreach (CONTACT_CATEGORIES as $category) echo '<option value="'.h($category).'">'.h($category).'</option>';
    echo '</select></div>';
    echo '<div class="lp-ask__field"><label for="lp-ask-subject">موضوع</label><input id="lp-ask-subject" name="subject" required minlength="3" maxlength="180" placeholder="در یک خط بگو موضوع چیست"></div>';
    echo '<div class="lp-ask__field lp-ask__field--full"><label for="lp-ask-message">متن پیام</label><textarea id="lp-ask-message" name="message" required minlength="10" maxlength="3000" rows="6" placeholder="زمینه و سؤال یا مشکل اصلی را بنویس"></textarea></div>';
    echo '<button class="lp__btn lp__btn--primary lp-ask__submit" type="submit">ارسال پیام به پشتیبانی</button></form>';
    echo '<p class="lp-ask__note">اطلاعات کافی بنویس و رمز عبور یا کد تأیید را هرگز در پیام نفرست.</p>';
    echo '</div><aside class="lp-ask__side"><div class="lp-ask__card"><span class="lp-ask__card-icon" aria-hidden="true">◇</span><h3>پاسخ سریع‌تر می‌خواهی؟</h3><p>پرسش‌های آموزشی را در انجمن بپرس؛ همان‌جا هم‌مسیرهایت و تیم ما پاسخ می‌دهند.</p><a class="lp__btn lp__btn--ghost lp__btn--sm" href="'.h(url('community')).'">رفتن به انجمن</a></div><div class="lp-ask__card lp-ask__card--gold"><span class="lp-ask__card-icon" aria-hidden="true">✦</span><h3>مشکل حساب یا پرداخت داری؟</h3><p>درخواستت را از مرکز پشتیبانی پنل ثبت کن تا با سابقهٔ حسابت بررسی شود.</p><a class="lp__btn lp__btn--ghost lp__btn--sm" href="'.h(url('dashboard/support')).'">مرکز پشتیبانی</a></div></aside></div></div></div></section>';

    // 04 — Social hub
    echo '<section class="ct-section"><div class="ct-wrap"><div class="ct-head ct-head--center"><span class="ct-eyebrow">شبکه‌های اجتماعی</span><h2 class="ct-title">ما را در شبکه‌های اجتماعی دنبال کن.</h2><p class="ct-lede">از جدیدترین آموزش‌ها، مطالب تخصصی و اخبار نوونتیکس باخبر شو.</p></div><ul class="ct-socials">';
    foreach ($socials as [$icon,$name,$handle,$href,$desc]) echo '<li class="ct-social"><a class="ct-social__link" href="'.h($href).'" target="_blank" rel="noopener noreferrer"><span class="ct-social__icon" aria-hidden="true">'.ct_icon($icon,26).'</span><span class="ct-social__body"><strong>'.h($name).'</strong><span class="ct-social__handle" dir="ltr">'.h($handle).'</span><span class="ct-social__desc">'.h($desc).'</span></span><span class="ct-social__go" aria-hidden="true">‹</span></a></li>';
    echo '</ul></div></section>';

    // 05 — FAQ
    $faqs=[
        ['چگونه می‌توانم با پشتیبانی نوونتیکس ارتباط برقرار کنم؟','فرم همین صفحه را پر کن یا از پنل حساب، بخش پشتیبانی را باز کن. اگر وارد حساب شده‌ای، نام و شماره‌ات از قبل پر می‌شود.'],
        ['چگونه مشکل حساب کاربری خود را گزارش کنم؟','دستهٔ «مشکلات حساب کاربری» را انتخاب کن و شمارهٔ موبایل حسابت، زمان بروز مشکل و متن دقیق پیام خطا را بنویس. رمز عبور یا کد تأیید را هرگز نفرست.'],
        ['اگر در مشاهده دوره‌ها مشکل داشته باشم چه کار کنم؟','دستهٔ «سؤالات مربوط به دوره‌ها» را انتخاب کن و نام دوره، نام جلسه و مرورگری که استفاده می‌کنی را بنویس. اگر پیام خطایی دیدی، همان متن را کامل کپی کن.'],
        ['چگونه درباره محتوای آموزشی سؤال بپرسم؟','برای پرسش آموزشی، انجمن بهترین جاست؛ سؤالت را با عنوان مشخص و کد کوتاه قابل اجرا بنویس. اگر پرسش به حساب یا دسترسی مربوط است، مسیر پشتیبانی را انتخاب کن.'],
        ['چگونه پیشنهاد یا انتقاد خود را ارسال کنم؟','دستهٔ «پیشنهاد و انتقاد» را انتخاب کن و بنویس کدام بخش را می‌گویی و چه تغییری پیشنهاد می‌دهی. پیشنهاد مشخص، قابل بررسی‌تر است.'],
    ];
    echo '<section class="ct-section ct-section--tint"><div class="ct-wrap ct-wrap--narrow"><div class="ct-head ct-head--center"><span class="ct-eyebrow">سؤال‌های متداول</span><h2 class="ct-title">پاسخ کوتاه به پرسش‌های رایج</h2></div><div class="ct-faq">';
    foreach ($faqs as $i=>[$q,$a]) echo '<details class="ct-faq__item"'.($i===0?' open':'').'><summary>'.h($q).'</summary><div class="ct-faq__body"><p>'.h($a).'</p></div></details>';
    echo '</div></div></section>';

    // 06 — Final CTA
    echo '<section class="ct-close"><div class="ct-wrap"><h2 class="ct-close__title">هنوز سؤالی باقی مانده؟</h2><p>ما برای شنیدن نظرات، سؤالات و پیشنهادهای تو آماده‌ایم.</p><a class="ct-btn ct-btn--gold" href="#contact-support">شروع گفتگو با پشتیبانی</a></div></section>';

    echo '</main>';
}

function ct_icon(string $name, int $size=24): string {
    $paths=[
        'mail'=>'<rect x="3" y="5" width="18" height="14" rx="3"/><path d="M4 7l8 6 8-6"/>',
        'screen'=>'<rect x="3" y="4" width="18" height="13" rx="2.5"/><path d="M8 20h8M12 17v3"/>',
        'community'=>'<circle cx="9" cy="9" r="3.2"/><path d="M3.5 19c.8-3 3-4.6 5.5-4.6S13.7 16 14.5 19"/><circle cx="17" cy="8.5" r="2.4"/><path d="M15.2 14.6c2.6-.4 4.6 1.2 5.3 4.4"/>',
        'instagram'=>'<rect x="4" y="4" width="16" height="16" rx="5"/><circle cx="12" cy="12" r="3.6"/><circle cx="17" cy="7" r="1" fill="currentColor" stroke="none"/>',
        'bale'=>'<rect x="3.5" y="5" width="17" height="14" rx="4"/><path d="M8 11.5l2.6 2.6 5.4-5.4"/>',
        'telegram'=>'<path d="M4 11.6l15.2-6.2c.7-.3 1.3.3 1.1 1l-2.6 12c-.2.8-1 1-1.6.5l-3.6-2.8-1.9 1.9c-.3.3-.7.3-1 0l.4-3.3 7-6.3-8.8 5.5-3.8-1.4c-.8-.3-.8-1.1-.4-1.4z" fill="currentColor" stroke="none"/>',
        'rubika'=>'<path d="M12 3.5l7.5 4.3v8.4L12 20.5 4.5 16.2V7.8z"/><path d="M12 8.2l3 4.6h-6z"/>',
        'aparat'=>'<circle cx="12" cy="12" r="8.2"/><path d="M10.2 8.8l5 3.2-5 3.2z"/>',
    ];
    $body=$paths[$name] ?? $paths['mail'];
    return '<svg viewBox="0 0 24 24" width="'.$size.'" height="'.$size.'" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round" focusable="false">'.$body.'</svg>';
}
/* Kept in step with the static build's view_terms(); the shared shape is what
   keeps the two deliverables from telling users different things. */
const TERMS_SECTIONS = [
    ['scope','این قوانین چه چیزی را پوشش می‌دهد؟','این صفحه شرایط استفاده از سایت، پنل کاربری، میزکار کد و انجمن Noventix را توضیح می‌دهد. با ساختن حساب یا استفاده از امکانات سایت، این شرایط را می‌پذیرید. اگر با بخشی از آن موافق نیستید، می‌توانید از امکاناتی که نیاز به حساب ندارند استفاده کنید یا پیش از ادامه با پشتیبانی گفت‌وگو کنید.',['سایت، پنل، میزکار و انجمن را دربر می‌گیرد.','ساخت حساب یعنی پذیرش این شرایط.','بخش‌های عمومی سایت بدون حساب هم قابل مطالعه‌اند.']],
    ['account','حساب کاربری و امنیت','برای استفاده از بخش‌های کاربری، اطلاعات صحیح و متعلق به خودتان را وارد کنید. شماره موبایل شناسه ورود شماست و رمز عبور را باید محرمانه نگه دارید. اگر نشانه‌ای از دسترسی مشکوک دیدید، از طریق پشتیبانی اطلاع دهید تا دسترسی‌ها بررسی شود. تا زمانی که موضوع بررسی نشده، فعالیت‌های انجام‌شده با حساب شما به همان حساب نسبت داده می‌شود.',['اطلاعات باید واقعی و متعلق به خودتان باشد.','رمز عبور را در اختیار دیگران قرار ندهید.','دسترسی مشکوک را سریع به پشتیبانی گزارش دهید.','یک حساب برای یک نفر؛ ساخت حساب جعلی مجاز نیست.']],
    ['verification','ورود با کد پیامکی و تأیید هویت','برای ثبت‌نام، شماره موبایل با کد یک‌بارمصرف تأیید می‌شود. ورودهای بعدی با شماره، رمز عبور و کپچا انجام می‌شود. کد تأیید فقط برای شماست و نباید آن را برای کسی بفرستید؛ حتی اگر فرستنده خود را از تیم Noventix معرفی کند. تعداد درخواست‌های کد در هر نشست محدود است تا از سوءاستفاده جلوگیری شود. اگر کد را چند بار اشتباه وارد کنید، برای مدتی باید صبر کنید.',['کد تأیید را با هیچ‌کس به اشتراک نگذارید.','درخواست کد محدود است تا از سوءاستفاده جلوگیری شود.','تلاش‌های ناموفق موقتاً محدود می‌شوند.']],
    ['learning','محتوای آموزشی و حقوق نشر','دوره‌ها، تمرین‌ها و مطالب سایت برای یادگیری شخصی ارائه می‌شوند. بازنشر، فروش یا ارائه آن‌ها به نام خود بدون اجازه صاحب اثر مجاز نیست. استفاده از منابع بیرونی هم تابع شرایط و مجوز همان منابع است. اگر برای تدریس یا کار تیمی به استفاده گسترده‌تر نیاز دارید، پیش از انتشار با ما هماهنگ کنید.',['مطالب برای یادگیری شخصی شماست.','بازنشر یا فروش بدون اجازه مجاز نیست.','به شرایط استفاده منابع بیرونی هم پایبند باشید.']],
    ['workspace','میزکار کد و فایل‌ها','در نسخه PHP، فایل‌های میزکار در پایگاه‌داده خصوصی حساب شما ذخیره می‌شوند. هنگام اجرای برنامه، یک نسخه از فایل‌ها به سرویس اجرای ایزوله ارسال می‌شود؛ این قابلیت فقط پس از راه‌اندازی سرویس در دسترس است. نسخه نمایشی استاتیک همچنان در مرورگر اجرا و نگهداری می‌شود. اطلاعات محرمانه یا داده شخصی دیگران را بارگذاری نکنید و از کارهای مهم نسخه پشتیبان بگیرید.',['فایل‌های نسخه PHP به حساب کاربری شما تعلق دارند.','کد فقط در سرویس ایزوله پیکربندی‌شده اجرا می‌شود.','محدودیت حجم، زمان و منابع اعمال می‌شود.','نسخه نمایشی استاتیک ذخیره‌سازی سروری ندارد.']],
    ['ai','استفاده از Nova و ابزارهای کمکی','Nova AI فعلاً غیرفعال و در وضعیت «به‌زودی» است؛ سهمیه‌ای مصرف نمی‌شود. تاریخچهٔ قبلی حذف نشده است. اطلاعات محرمانه یا داده شخصی دیگران را در پرسش‌ها وارد نکنید.',['پاسخ Nova ممکن است نادرست باشد؛ خودتان بررسی کنید.','Nova فعلاً فعال نیست و سهمیه مصرف نمی‌کند.','داده محرمانه در پرسش‌ها وارد نکنید.']],
    ['community','انجمن و تعامل با دیگران','در پست‌ها، نظرات و گفت‌وگوها محترمانه و مرتبط با موضوع مشارکت کنید. انتشار محتوای آزاردهنده، فریبنده، ناقض حقوق دیگران یا اطلاعات خصوصی افراد بدون رضایتشان مجاز نیست. پست‌ها و نظرات شما برای دیگر اعضای انجمن قابل مشاهده است، پس پیش از انتشار مطمئن شوید که انتشارشان را تأیید می‌کنید. در صورت مشاهده تخلف می‌توانید موضوع را به پشتیبانی گزارش دهید.',['محتوا برای دیگر اعضا قابل مشاهده است.','توهین، فریب و نقض حقوق دیگران مجاز نیست.','اطلاعات خصوصی دیگران را بدون اجازه منتشر نکنید.','تخلف‌ها را به پشتیبانی گزارش دهید.']],
    ['content','محتوای کاربران و مسئولیت آن','مسئولیت آنچه منتشر می‌کنید با خودتان است. با انتشار محتوا در انجمن، به Noventix اجازه می‌دهید آن را در همان فضا نمایش دهد و برای خوانایی یا دسته‌بندی، ویرایش‌های جزئی روی آن انجام دهد. مالکیت اثر همچنان از شماست. اگر محتوایی منتشر کردید که باید حذف شود، از پشتیبانی درخواست کنید؛ در موارد نقض قوانین ممکن است محتوا بدون اطلاع قبلی حذف شود.',['مسئولیت محتوای منتشرشده با شماست.','مالکیت اثر شما حفظ می‌شود.','Noventix می‌تواند محتوای ناقض قوانین را حذف کند.']],
    ['plans','پلن‌ها، پرداخت و لغو','امکانات هر پلن در صفحه قیمت‌گذاری توضیح داده شده‌اند. فعال‌سازی اشتراک پس از تأیید پرداخت انجام می‌شود و تا پایان دوره اعتبار دارد. ثبت درخواست یا نمایش فرم اشتراک به‌معنای پرداخت موفق نیست. اگر دوره‌ای تمدید نشود، دسترسی به امکانات همان پلن در پایان دوره متوقف می‌شود و حساب شما حذف نمی‌شود. برای لغو یا تغییر پلن از پشتیبانی کمک بگیرید.',['دسترسی پولی پس از تأیید پرداخت فعال می‌شود.','پایان دوره یعنی پایان دسترسی، نه حذف حساب.','تغییر یا لغو پلن از مسیر پشتیبانی انجام می‌شود.']],
    ['fair-use','استفاده منصفانه و محدودیت‌ها','امکانات سایت برای یادگیری طراحی شده‌اند، نه برای بهره‌برداری خودکار یا انبوه. تلاش برای دورزدن محدودیت‌ها، استخراج انبوه محتوا، بارگذاری مخرب روی سرویس یا دسترسی برنامه‌نویسی‌شده بدون هماهنگی مجاز نیست. در صورت مشاهده چنین الگوهایی، دسترسی محدود یا موقتاً متوقف می‌شود تا موضوع بررسی شود.',['استفاده خودکار یا انبوه مجاز نیست.','دورزدن محدودیت‌ها و بارگذاری مخرب پیامد دارد.','در موارد مشکوک، دسترسی موقتاً محدود می‌شود.']],
    ['availability','دسترس‌پذیری خدمات','ممکن است برای نگهداری، به‌روزرسانی یا رفع خطا، بخشی از خدمات موقتاً در دسترس نباشد. عملکرد بعضی قابلیت‌ها مانند اجرای کد به اتصال اینترنت، مرورگر و بسته‌های سازگار نیز وابسته است. تلاش می‌کنیم تغییرات را از قبل اطلاع دهیم، اما در همه موارد ممکن نیست. در صورت بروز مشکل، جزئیات خطا و زمان آن را از طریق پشتیبانی ارسال کنید.',['نگهداری و رفع خطا می‌تواند باعث قطع موقت شود.','بعضی قابلیت‌ها به اینترنت و مرورگر وابسته‌اند.','گزارش دقیق خطا به رفع سریع‌تر کمک می‌کند.']],
    ['ip','مالکیت معنوی Noventix','نام، نشان و طراحی Noventix و ساختار محتوایی سایت متعلق به این مجموعه است. استفاده از آن‌ها در پروژه شخصی شما برای تمرین آزاد است، اما استفاده تجاری، ساخت سرویس مشابه با همان هویت یا معرفی محصول خود به نام Noventix مجاز نیست. برای همکاری یا استفاده خاص، پیش از هر اقدام با ما هماهنگ کنید.',['هویت و طراحی سایت متعلق به Noventix است.','استفاده تجاری یا معرفی محصول دیگر مجاز نیست.']],
    ['liability','محدوده مسئولیت','محتوای آموزشی با دقت تهیه می‌شود، اما تضمینی برای درست‌بودن همه‌جانبه یا مناسب‌بودن آن برای هدف خاص شما داده نمی‌شود. Noventix مسئول نتایج تصمیم‌هایی که بر پایه محتوا یا خروجی ابزارهای سایت می‌گیرید، نیست. استفاده از آموخته‌ها در پروژه واقعی، با ارزیابی و مسئولیت خودتان انجام می‌شود.',['محتوا با دقت تهیه می‌شود، اما تضمین مطلق نیست.','مسئولیت تصمیم‌های شما با خودتان است.']],
    ['privacy','حریم خصوصی و نگهداری اطلاعات','برای ارائه خدمات، اطلاعاتی مانند نام، شماره موبایل و پیشرفت یادگیری شما نگهداری می‌شود. این اطلاعات برای نمایش داشبورد، مدیریت دسترسی و پشتیبانی استفاده می‌شود و بدون دلیل روشن در اختیار دیگران قرار نمی‌گیرد. جزئیات بیشتر در صفحه حریم خصوصی آمده است. اگر می‌خواهید درباره اطلاعات حساب شما توضیح بیشتری بگیرید، از پشتیبانی بپرسید.',['اطلاعات حساب برای ارائه خدمات نگهداری می‌شود.','جزئیات بیشتر در صفحه حریم خصوصی است.']],
    ['termination','تعلیق و پایان دسترسی','اگر این شرایط نقض شود، ممکن است دسترسی شما محدود یا متوقف شود. در موارد کم‌اهمیت، ابتدا تذکر داده می‌شود؛ اما در مواردی مانند تهدید امنیت دیگران یا سوءاستفاده آشکار، ممکن است دسترسی بدون اطلاع قبلی محدود شود. اگر با این تصمیم موافق نیستید، می‌توانید از پشتیبانی درخواست بررسی مجدد کنید.',['نقض شرایط می‌تواند به محدودشدن دسترسی منجر شود.','امکان درخواست بررسی مجدد وجود دارد.']],
    ['updates','تغییر این شرایط و ارتباط با ما','ممکن است برای روشن‌ترشدن شیوه استفاده از خدمات، متن این صفحه تغییر کند. نسخه منتشرشده در همین صفحه مبنای اطلاع‌رسانی تغییرات است و در تغییرات مهم، از طریق اعلان‌های سایت اطلاع می‌دهیم. اگر درباره این شرایط یا نحوه استفاده از امکانات پرسشی دارید، پیش از ادامه با پشتیبانی تماس بگیرید.',['نسخه منتشرشده در همین صفحه معتبر است.','تغییرات مهم از طریق اعلان‌ها اطلاع داده می‌شود.']],
];
function terms_list(array $points): void {
    if (!$points) return;
    echo '<ul class="terms-points">';
    foreach ($points as $point) echo '<li>'.h($point).'</li>';
    echo '</ul>';
}
function page_terms(): void {
    echo '<main><header class="terms-hero"><div class="container terms-hero-inner"><span class="eyebrow">راهنمای استفاده از خدمات</span><h1>قوانین و مقررات</h1><p>پیش از استفاده از امکانات Noventix، با حقوق و مسئولیت‌های خود در این فضا آشنا شوید. این راهنما به زبان ساده نوشته شده تا بتوانید بخش موردنیازتان را سریع پیدا کنید.</p><div class="terms-hero-facts"><span>'.fa(count(TERMS_SECTIONS)).' بخش</span><span>زبان ساده</span><span>آخرین بازنگری: مهر ۱۴۰۵</span></div></div></header><div class="container terms-layout"><nav class="terms-nav" aria-label="فهرست بخش‌های قوانین"><strong>در این صفحه</strong><ol>';
    foreach (TERMS_SECTIONS as $section) echo '<li><a href="#'.h($section[0]).'">'.h($section[1]).'</a></li>';
    echo '</ol></nav><div class="terms-content"><div class="terms-intro"><strong>خلاصه‌ای برای شروع</strong><p>از حساب و فایل‌های خود محافظت کنید، به حقوق دیگران احترام بگذارید و برای پیگیری هر مشکل از مسیر پشتیبانی استفاده کنید.</p><ul class="terms-points"><li>اطلاعات محرمانه را در میزکار و پرسش‌های Nova وارد نکنید.</li><li>فایل‌های نسخه PHP خصوصی و سروری‌اند؛ از کارهای مهم پشتیبان بگیرید.</li><li>پاسخ‌های Nova و خروجی کد را پیش از استفاده واقعی خودتان بسنجید.</li></ul></div>';
    foreach (TERMS_SECTIONS as $index => $section) {
        echo '<section id="'.h($section[0]).'" class="terms-section" aria-labelledby="heading-'.h($section[0]).'"><div class="terms-section-heading"><span aria-hidden="true">'.fa(str_pad((string)($index+1),2,'0',STR_PAD_LEFT)).'</span><h2 id="heading-'.h($section[0]).'">'.h($section[1]).'</h2></div><p>'.h($section[2]).'</p>';
        terms_list($section[3]);
        echo '</section>';
    }
    echo '<div class="terms-contact"><div><h2>سؤالی درباره قوانین دارید؟</h2><p>برای روشن‌شدن شرایط استفاده یا گزارش مشکل، از پشتیبانی کمک بگیرید.</p></div>'; linkto('dashboard/support','تماس با پشتیبانی ←','btn btn-primary'); echo '</div></div></div></main>';
}
function page_privacy(): void {
    $items = [
        ['account','اطلاعات حساب','برای ساخت حساب و ورود، نام، شماره موبایل و رمز عبور دریافت می‌شود. شماره موبایل پس از نرمال‌سازی به‌عنوان شناسهٔ حساب ذخیره می‌شود و رمز عبور هرگز به‌صورت متن ساده نگهداری نمی‌شود.',['رمز عبور با الگوریتم هش ذخیره می‌شود.','شماره موبایل برای ورود و ارتباط ضروری است.']],
        ['learning','داده‌های یادگیری','ثبت‌نام دوره‌ها، پیشرفت درس‌ها، پروژه‌های تکمیل‌شده و رویدادهای آموزشی برای نمایش مسیر شخصی و محاسبهٔ پیشرفت نگهداری می‌شوند. این داده‌ها برای بهترکردن تجربهٔ همان حساب استفاده می‌شوند.',['پیشرفت شما به حساب خودتان متصل است.','پروژهٔ تأییدشده می‌تواند در پروفایل مهارتی نمایش داده شود.']],
        ['workspace','میزکار کد و فایل‌ها','فایل‌های میزکار سروری در فضای خصوصی حساب ذخیره می‌شوند و اجرای کد در سرویس ایزولهٔ پیکربندی‌شده انجام می‌شود. فایل‌ها و خروجی‌ها عمومی نیستند؛ بااین‌حال نباید رمز، کلید دسترسی یا دادهٔ شخصی دیگران را بارگذاری کنید.',['دسترسی فایل‌ها به مالک حساب محدود است.','برای کارهای مهم، نسخهٔ پشتیبان جداگانه نگه دارید.','حذف پروژه ابتدا آن را از دسترس عادی خارج می‌کند.']],
        ['community','انجمن و پروفایل مهارتی','پست‌ها، پاسخ‌ها، نام نمایشی و بخش‌های عمومی پروفایل مهارتی برای اعضای انجمن قابل مشاهده است. شماره موبایل و اطلاعات ورود عمومی نمی‌شود. پیش از انتشار، مطمئن شوید محتوای شما برای فضای عمومی مناسب است.',['محتوای انجمن عمومی است.','شماره موبایل شما نمایش داده نمی‌شود.','اطلاعات خصوصی دیگران را منتشر نکنید.']],
        ['messages','پیام‌های مستقیم','گفت‌وگوهای مستقیم فقط میان اعضایی شکل می‌گیرد که درخواست ارتباط را پذیرفته‌اند. متن پیام‌ها برای ارائهٔ قابلیت پیام‌رسانی و رسیدگی به گزارش‌های سوءاستفاده نگهداری می‌شود.',['درخواست پیام پیش از شروع گفت‌وگو نیاز به پذیرش دارد.','محتوای پیام را با اطلاعات حساس پر نکنید.']],
        ['security','امنیت و نشست','برای محافظت از حساب، نشست‌ها با کوکی‌های امن، محدودیت زمانی، توکن CSRF و تأیید شماره مدیریت می‌شوند. کدهای یک‌بارمصرف به‌صورت هش نگهداری و پس از مصرف یا انقضا بی‌اعتبار می‌شوند.',['کد تأیید و رمز را با کسی به اشتراک نگذارید.','در صورت مشاهدهٔ ورود مشکوک، سریعاً پشتیبانی را خبر کنید.']],
        ['usage','استفاده از داده','اطلاعات برای ورود، ارائهٔ دوره‌ها، اجرای پروژه، نمایش داشبورد، پشتیبانی و بهبود پایداری سرویس استفاده می‌شود. اطلاعات حساب برای فروش یا تبلیغات نامرتبط در اختیار دیگران قرار نمی‌گیرد.',['استفاده از داده باید با ارائهٔ خدمت مرتبط باشد.','اطلاعات شما فروخته نمی‌شود.']],
        ['rights','حقوق شما','می‌توانید دربارهٔ داده‌های حساب خود توضیح بخواهید، اصلاح اطلاعات را درخواست کنید یا برای حذف حساب و داده‌های مرتبط با پشتیبانی تماس بگیرید. بعضی سوابق لازم برای امنیت، پرداخت یا الزامات قانونی ممکن است طبق مدت نگهداری مربوط حفظ شوند.',['درخواست اصلاح یا حذف را از پشتیبانی ارسال کنید.','پاسخ درخواست‌ها پس از بررسی مالکیت حساب انجام می‌شود.']],
        ['changes','تغییرات این صفحه','اگر شیوهٔ نگهداری یا استفاده از داده‌ها تغییر کند، متن این صفحه به‌روزرسانی می‌شود. نسخهٔ منتشرشده در همین صفحه مرجع اطلاع‌رسانی است و تغییرات مهم از مسیر اعلان‌های سایت اطلاع داده می‌شود.',['تاریخ و محتوای صفحه را پیش از استفادهٔ مهم بررسی کنید.']],
    ];
    echo '<main><header class="terms-hero privacy-hero"><div class="container terms-hero-inner"><span class="eyebrow">شفافیت دربارهٔ داده‌ها</span><h1>حریم خصوصی</h1><p>در Noventix می‌خواهیم بدانید چه اطلاعاتی دریافت می‌شود، چرا به آن نیاز داریم، چه کسانی به آن دسترسی دارند و برای کنترل آن چه گزینه‌هایی دارید.</p><div class="terms-hero-facts"><span>'.fa(count($items)).' موضوع روشن</span><span>رمزها به‌صورت هش</span><span>عدم فروش اطلاعات</span></div></div></header><div class="container terms-layout"><nav class="terms-nav" aria-label="فهرست حریم خصوصی"><strong>در این صفحه</strong><ol>';
    foreach ($items as $item) echo '<li><a href="#privacy-'.h($item[0]).'">'.h($item[1]).'</a></li>';
    echo '</ol></nav><div class="terms-content"><div class="terms-intro"><strong>خلاصهٔ سریع</strong><p>اطلاعات لازم برای ارائهٔ خدمت را جمع‌آوری می‌کنیم، دسترسی را محدود نگه می‌داریم و اطلاعات ورود را به‌صورت قابل خواندن ذخیره نمی‌کنیم.</p><ul class="terms-points"><li>شماره موبایل شناسهٔ ورود و تأیید حساب است.</li><li>محتوای انجمن عمومی است؛ فایل‌های میزکار سروری خصوصی‌اند.</li><li>برای اصلاح یا حذف اطلاعات، از مسیر پشتیبانی درخواست بدهید.</li></ul></div>';
    foreach ($items as $index => $item) {
        echo '<section id="privacy-'.h($item[0]).'" class="terms-section" aria-labelledby="privacy-heading-'.h($item[0]).'"><div class="terms-section-heading"><span aria-hidden="true">'.fa(str_pad((string)($index+1),2,'0',STR_PAD_LEFT)).'</span><h2 id="privacy-heading-'.h($item[0]).'">'.h($item[1]).'</h2></div><p>'.h($item[2]).'</p>'; terms_list($item[3]); echo '</section>';
    }
    echo '<div class="terms-contact"><div><h2>دربارهٔ اطلاعات حسابتان پرسشی دارید؟</h2><p>درخواست توضیح، اصلاح یا حذف اطلاعات را از مسیر امن پشتیبانی ارسال کنید.</p></div>'; linkto('contact','تماس با ما ←','btn btn-primary'); echo '</div></div></div></main>';
}
function page_member(int $id): void {
    $profile=skill_profile_for($id);
    if (!$profile) { page_not_found(); return; }
    $viewer=user();
    $own=$viewer && (int)$viewer['id']===$id;
    $description='پروفایل مهارتی '.$profile['name'].' در Noventix؛ '.fa($profile['level']['xp']).' XP و '.fa(count($profile['completions'])).' پروژه تکمیل‌شده.';
    head_page('پروفایل مهارتی '.$profile['name'],$description,false,!$own); notice();
    page_skill_profile($profile,$own,(bool)$viewer); foot_page();
}
function page_community(): void {
    global $me;
    $posts=q('SELECT p.id,p.title,p.body,p.created_at,p.user_id,u.name,u.phone FROM community_posts p JOIN users u ON u.id=p.user_id ORDER BY p.id DESC LIMIT 30')->fetchAll();
    $memberCount=(int)q('SELECT COUNT(*) FROM users WHERE '.member_phone_condition())->fetchColumn();
    $projectCount=(int)q('SELECT COUNT(*) FROM project_completions')->fetchColumn();
    head_page('انجمن','پرسش، تجربه و گفت‌وگو میان یادگیرندگان و متخصصان Noventix.'); notice(); echo '<main><header class="community-hero"><div class="container community-hero-grid"><div><span class="eyebrow">جامعهٔ Noventix</span><h1>یادگیری وقتی عمیق‌تر می‌شود که با دیگران ادامه پیدا کند.</h1><p class="lead">اینجا جایی برای پرسیدن سؤال، نشان‌دادن مسیر حل مسئله و پیدا کردن هم‌مسیرهای یادگیری است؛ محترمانه، کاربردی و نزدیک به پروژه.</p><div class="hero-actions">'; linkto('learners','دیدن پروفایل‌های مهارتی ←','btn btn-primary'); if (!$me) linkto('login','عضویت در جامعه','btn btn-outline'); echo '</div></div><div class="community-hero-card"><span class="about-card-mark">◇</span><strong>یک سؤال خوب، شروع یک مسیر است.</strong><p>قبل از پرسیدن، مسئله و خطایی را که دیده‌ای بنویس؛ پاسخ‌های دقیق‌تری می‌گیری و دیگران هم بهتر یاد می‌گیرند.</p><div class="about-mini-stats"><span><b>'.fa($memberCount).'</b> عضو تأییدشده</span><span><b>'.fa($projectCount).'</b> تکمیل پروژه</span></div></div></div></header><section class="section container"><div class="community-guidelines"><div><span class="eyebrow">راهنمای مشارکت</span><h2>چطور عضو مفیدتری برای جامعه باشیم؟</h2><p class="muted">جامعه زمانی ارزشمند است که هر پست، یا مسئله‌ای را روشن کند یا تجربه‌ای را به تجربهٔ دیگران اضافه کند.</p></div><div class="guideline-list"><article><span>۱</span><div><h3>مسئله را دقیق بنویس</h3><p>موضوع، تلاش‌های انجام‌شده و متن خطا را بدون اطلاعات حساس اضافه کن.</p></div></article><article><span>۲</span><div><h3>به تجربه‌ها احترام بگذار</h3><p>پاسخ را نقد کن، نه شخص را؛ اگر راه‌حل دیگری داری با دلیل توضیح بده.</p></div></article><article><span>۳</span><div><h3>نتیجه را برگردان</h3><p>اگر راه‌حل جواب داد یا نداد، نتیجه را بنویس تا پست برای نفر بعد هم مفید بماند.</p></div></article></div></div></section><section class="section community-feed-section"><div class="container"><div class="section-header"><span class="eyebrow">گفت‌وگوهای اخیر</span><h2>از تجربه‌های هم یاد می‌گیریم</h2><p>پرسش‌ها و پاسخ‌ها را دنبال کن یا اولین گفت‌وگوی خودت را شروع کن.</p></div>';
    if ($me) { echo '<div class="panel-card community-compose"><div><span class="eyebrow">شروع یک گفت‌وگو</span><h2>چه چیزی در مسیرت چالش‌برانگیز است؟</h2><p class="muted">سؤال واضح، زمینهٔ کافی و یک عنوان مشخص بنویس.</p></div>'; form_start('community/create','stack-form'); echo '<label>عنوان<input name="title" required minlength="5" maxlength="180" placeholder="مثلاً چرا مدل من روی دادهٔ جدید ضعیف است؟"></label><label>متن<textarea name="body" required minlength="10" maxlength="5000" rows="5" placeholder="زمینه، تلاش‌های انجام‌شده و سؤال اصلی را بنویسید"></textarea></label><button class="btn btn-primary">ثبت در انجمن</button></form></div>'; } else { echo '<div class="community-join panel-card"><div><span class="eyebrow">عضویت رایگان</span><h2>برای پرسیدن و پاسخ‌دادن وارد شوید</h2><p class="muted">با یک حساب تأییدشده می‌توانی پست بسازی، به گفت‌وگوها پاسخ بدهی و پروفایل مهارتی داشته باشی.</p></div>'; linkto('login','ورود یا ثبت‌نام ←','btn btn-primary'); echo '</div>'; }
    echo '<div class="community-list">'; if (!$posts) echo '<div class="empty-state">هنوز گفت‌وگویی ثبت نشده است. اولین سؤال را شما شروع کنید.</div>';
    foreach ($posts as $p) { echo '<article class="post-card"><div class="meta-row"><span class="pill">'.h($p['created_at']).'</span><a class="profile-link" href="'.h(url('member/'.$p['user_id'])).'">'.h($p['name'] ?: mb_substr($p['phone'],0,4).'****').'</a>'.($me && (int)$p['user_id']!==(int)$me['id'] ? '<a class="text-button" href="'.h(url('member/'.$p['user_id'])).'">پروفایل مهارتی</a>' : '').'</div><h2>'.h($p['title']).'</h2><p>'.nl2br(h($p['body'])).'</p>'; community_post_controls($p,$me,'community'); $replies=q('SELECT r.user_id,r.body,r.created_at,u.name,u.phone FROM community_replies r JOIN users u ON u.id=r.user_id WHERE r.post_id=? ORDER BY r.id',[$p['id']])->fetchAll(); if ($replies) { echo '<div class="replies">'; foreach ($replies as $r) echo '<div class="reply"><a class="profile-link" href="'.h(url('member/'.$r['user_id'])).'">'.h($r['name'] ?: mb_substr($r['phone'],0,4).'****').'</a><p>'.nl2br(h($r['body'])).'</p></div>'; echo '</div>'; } if ($me) { form_start('community/reply','reply-form'); echo '<input type="hidden" name="post_id" value="'.(int)$p['id'].'"><textarea name="body" required minlength="10" maxlength="5000" rows="3" placeholder="پاسخ شما"></textarea><button class="btn btn-outline">ارسال پاسخ</button></form>'; } echo '</article>'; } echo '</div></div></section></main>'; foot_page();
}
function page_help(): void {
    $topics = [
        ['account','حساب و ورود','ثبت‌نام با شماره موبایل و رمز عبور، ورود و خروج از حساب و رفع خطاهای رایج.','login'],
        ['learning','مسیر یادگیری','انتخاب دوره، ثبت پیشرفت درس‌ها، تکمیل تمرین و استفاده از پروفایل مهارتی برای دنبال‌کردن رشد.','courses'],
        ['workspace','میزکار کد','ساخت پروژه، افزودن فایل Python و CSV، اجرای کد و خواندن خروجی؛ همراه با نکات ایمنی برای داده‌ها.','projects'],
        ['community','انجمن و پیام‌ها','پرسیدن سؤال، پاسخ‌دادن، دیدن پروفایل مهارتی و شروع گفت‌وگو با اعضای پذیرفته‌شده.','community'],
        ['privacy','امنیت و حریم خصوصی','اطلاعاتی که نگهداری می‌شود، شیوهٔ محافظت از حساب و راه درخواست اصلاح یا حذف داده‌ها.','privacy'],
        ['support','پشتیبانی','اگر خطای فنی، مشکل پرداخت یا مسئله‌ای دربارهٔ حساب داری، درخواستت را با جزئیات ارسال کن.','dashboard/support'],
    ];
    echo '<main><header class="help-hero"><div class="container help-hero-inner"><span class="eyebrow">مرکز راهنمای Noventix</span><h1>برای هر قدم، یک راهنمای روشن</h1><p>از شروع حساب تا اجرای اولین پروژه، پاسخ‌های کاربردی را سریع پیدا کن. اگر جواب سؤال خودت را پیدا نکردی، تیم پشتیبانی و جامعهٔ یادگیرندگان کنار تو هستند.</p><div class="help-search-hint"><span aria-hidden="true">⌕</span><span>موضوعت را انتخاب کن یا از جست‌وجوی مرورگر برای پیدا کردن واژه استفاده کن.</span></div></div></header><section class="section container"><div class="help-topic-grid">';
    foreach ($topics as $topic) { echo '<article class="help-topic"><div class="help-topic-icon">'.h($topic[0][0]).'</div><div><span class="eyebrow">راهنمای '.h($topic[0]).'</span><h2>'.h($topic[1]).'</h2><p>'.h($topic[2]).'</p>'; linkto($topic[3],'مشاهدهٔ راهنما ←','inline-link'); echo '</div></article>'; }
    echo '</div></section><section class="section help-faq-section"><div class="container"><div class="section-header"><span class="eyebrow">سؤال‌های متداول</span><h2>پاسخ کوتاه به شروع‌های رایج</h2></div><div class="help-faq"><details open><summary>برای شروع یادگیری از کجا بروم؟</summary><p>اگر تازه شروع کرده‌ای، یک دورهٔ پایه را انتخاب کن و هم‌زمان یکی از پروژه‌های کوچک را در میزکار اجرا کن. هدف این است که هر جلسه به یک خروجی قابل مشاهده ختم شود.</p></details><details><summary>چرا پیشرفت من ذخیره نشده است؟</summary><p>ذخیرهٔ پیشرفت به حساب واردشده و ثبت موفق فعالیت وابسته است. یک‌بار از فعال‌بودن نشست مطمئن شو و اگر مشکل ادامه داشت، نام دوره، زمان و پیام خطا را برای پشتیبانی بفرست.</p></details><details><summary>آیا فایل‌های میزکار عمومی هستند؟</summary><p>فایل‌های میزکار سروری فقط برای مالک حساب در دسترس‌اند؛ اما برای امنیت، رمزها، کلیدها و دادهٔ شخصی دیگران را در هیچ پروژه‌ای قرار نده.</p></details><details><summary>چطور سؤال بهتری در انجمن بپرسم؟</summary><p>عنوان مشخص، هدف، کد کوتاه قابل اجرا، ورودی نمونه و متن کامل خطا را بنویس. اطلاعات حساس و شماره تماس را حذف کن.</p></details></div></div></section><section class="section container"><div class="help-contact"><div><span class="eyebrow">هنوز پاسخ را پیدا نکردی؟</span><h2>با جامعه یا پشتیبانی ادامه بده</h2><p>برای سؤال آموزشی به انجمن برو و برای مشکل حساب یا سرویس، درخواست پشتیبانی ثبت کن.</p></div><div class="hero-actions">'; linkto('community','رفتن به انجمن','btn btn-outline'); linkto('dashboard/support','ثبت درخواست پشتیبانی','btn btn-primary'); echo '</div></div></section></main>';
}
function page_login(bool $register=false): void {
    $existing=user();
    if ($existing && trim((string)$existing['name'])!=='') redirect('dashboard');
    $captcha=$register ? '' : captcha_code();
    $registration=$register ? ($_SESSION['registration_form'] ?? []) : [];
    if ($register) unset($_SESSION['registration_form']);
    head_page($register?'ثبت‌نام':'ورود به حساب',$register?'ساخت حساب کاربری با شماره موبایل در Noventix.':'ورود به حساب کاربری Noventix با شماره موبایل و رمز عبور.'); notice();
    echo '<main class="auth-page"><div class="auth-shell"><section class="auth-card"><img src="/assets/nova.png" alt="مسکات Nova" width="64" height="64"><h1>'.($register?'ساخت حساب کاربری':'ورود به حساب').'</h1><p class="muted">'.($register?'برای شروع، مشخصات خود را وارد کنید و حساب جدید بسازید.':'خوش برگشتی! با شماره موبایل و رمز عبورت وارد حساب شو.').'</p>';
    $switch='<nav class="auth-switch" aria-label="انتقال بین ورود و ثبت‌نام">';
    $switch.=$register ? '<span>قبلاً حساب ساخته‌ای؟</span><a href="'.h(url('login')).'">ورود به حساب</a>' : '<span>هنوز حساب نداری؟</span><a href="'.h(url('register')).'">ساخت حساب جدید</a>';
    $switch.='</nav>';
    if ($register) {
    form_start('auth/request','stack-form',true); echo '<h2>ایجاد حساب</h2><label>نام<input name="first_name" required minlength="2" maxlength="50" autocomplete="given-name" value="'.h((string)($registration['first_name'] ?? '')).'" /></label><label>نام خانوادگی<input name="last_name" required minlength="2" maxlength="50" autocomplete="family-name" value="'.h((string)($registration['last_name'] ?? '')).'" /></label><label>شماره موبایل<input type="tel" dir="ltr" name="phone" required data-validation="phone" placeholder="09123456789 یا +989123456789" autocomplete="tel" value="'.h((string)($registration['phone'] ?? '')).'" /></label><label>رمز عبور<span class="password-field"><input id="register-password" type="password" name="password" required minlength="8" maxlength="72" autocomplete="new-password" data-validation="password"><button type="button" class="password-toggle" data-password-toggle="register-password" aria-controls="register-password" aria-pressed="false" aria-label="نمایش رمز" title="نمایش رمز"><svg class="password-icon password-icon-show" viewBox="0 0 24 24" aria-hidden="true"><path d="M2 12s3.5-6 10-6 10 6 10 6-3.5 6-10 6S2 12 2 12Z"/><circle cx="12" cy="12" r="2.5"/></svg><svg class="password-icon password-icon-hide" viewBox="0 0 24 24" aria-hidden="true"><path d="m3 3 18 18M10.6 6.2A10.6 10.6 0 0 1 12 6c6.5 0 10 6 10 6a17.5 17.5 0 0 1-3.2 3.7M6.1 6.1C3.4 8 2 12 2 12s3.5 6 10 6a10.6 10.6 0 0 0 3.4-.5"/></svg></button></span></label><label>تکرار رمز عبور<span class="password-field"><input id="register-password-confirmation" type="password" name="password_confirmation" required minlength="8" maxlength="72" autocomplete="new-password" data-validation="password-confirmation" data-password-match="register-password"><button type="button" class="password-toggle" data-password-toggle="register-password-confirmation" aria-controls="register-password-confirmation" aria-pressed="false" aria-label="نمایش رمز" title="نمایش رمز"><svg class="password-icon password-icon-show" viewBox="0 0 24 24" aria-hidden="true"><path d="M2 12s3.5-6 10-6 10 6 10 6-3.5 6-10 6S2 12 2 12Z"/><circle cx="12" cy="12" r="2.5"/></svg><svg class="password-icon password-icon-hide" viewBox="0 0 24 24" aria-hidden="true"><path d="m3 3 18 18M10.6 6.2A10.6 10.6 0 0 1 12 6c6.5 0 10 6 10 6a17.5 17.5 0 0 1-3.2 3.7M6.1 6.1C3.4 8 2 12 2 12s3.5 6 10 6a10.6 10.6 0 0 0 3.4-.5"/></svg></button></span></label><p class="fine-print">رمز باید دست‌کم ۸ نویسه و شامل حرف انگلیسی و عدد باشد.</p><button class="btn btn-primary">ثبت‌نام در سایت</button></form>';
    } else {
    form_start('auth/login','stack-form',true); echo '<label>شماره موبایل<input type="tel" dir="ltr" name="phone" required data-validation="phone" placeholder="09123456789 یا +989123456789" autocomplete="username"></label><label>رمز عبور<input type="password" name="password" required autocomplete="current-password"></label><div class="captcha-box"><strong dir="ltr">'.h($captcha).'</strong><span>کد امنیتی را وارد کنید</span></div><label>کپچا<input name="captcha" required maxlength="5" pattern="[A-Za-z0-9]{5}" dir="ltr" autocomplete="off"></label><button class="btn btn-primary">ورود به حساب</button></form>';
    }
    echo $switch;
    echo '</section></div></main>'; foot_page();
}
function page_admin_login(): void {
    $u=require_user();
    if ($u['phone']!==(config_value('ADMIN_PHONE') ?: '')) { http_response_code(403); exit('دسترسی مجاز نیست.'); }
    header('Cache-Control: private, no-store');
    $setup=admin_password_setup_available($u);
    if ($u['role']==='admin' && !$setup) redirect('dashboard');
    head_page($setup?'تعیین رمز جدید مدیریت':'ورود مدیر','تأیید ورود به پنل مدیریت.'); notice();
    $captcha=captcha_code();
    echo '<main class="auth-page"><div class="auth-shell"><section class="auth-card">';
    if ($setup) {
        echo '<h1>تعیین رمز جدید مدیریت</h1><p class="muted">برای تأیید مالکیت، رمز فعلی حسابی را که با آن وارد سایت می‌شوید وارد کنید؛ سپس رمز جدید مدیریت را انتخاب کنید. این مجوز یک‌بارمصرف است.</p>';
        form_start('auth/admin-password','stack-form',true);
        echo '<label>رمز فعلی حساب شما<input type="password" dir="ltr" name="account_password" required autocomplete="current-password"></label><label>رمز جدید مدیریت<input type="password" dir="ltr" name="new_password" required minlength="12" maxlength="72" autocomplete="new-password" aria-describedby="admin-password-help"></label><p id="admin-password-help" class="fine-print">۱۲ تا ۷۲ نویسه، شامل حرف انگلیسی و عدد؛ رمز را فقط در همین فرم وارد کنید.</p><label>تکرار رمز جدید مدیریت<input type="password" dir="ltr" name="password_confirmation" required minlength="12" maxlength="72" autocomplete="new-password"></label>';
    } else {
        echo '<h1>ورود به مدیریت</h1><p class="muted">برای ادامه، رمز مدیریت و کد امنیتی را وارد کنید.</p>';
        form_start('auth/admin','stack-form',true);
        echo '<label>رمز مدیریت<input type="password" dir="ltr" name="password" required autocomplete="current-password"></label>';
    }
    echo '<div class="captcha-box"><strong dir="ltr">'.h($captcha).'</strong><span>کد امنیتی را وارد کنید</span></div><label>کپچا<input name="captcha" required maxlength="5" pattern="[A-Za-z0-9]{5}" dir="ltr" autocomplete="off"></label><button class="btn btn-primary">'.($setup?'ذخیرهٔ رمز جدید و ورود به مدیریت':'ورود به پنل مدیریت').'</button></form></section></div></main>';
    foot_page();
}
function page_verify(): void {
    $phone=$_SESSION['verify_phone'] ?? ''; if (!$phone) redirect('login');
    head_page('تأیید شماره','تأیید کد پیامک‌شده.'); notice(); echo '<main class="auth-page"><div class="auth-shell"><section class="auth-card"><h1>کد تأیید را وارد کنید</h1><p class="muted" dir="ltr">'.h($phone).'</p>'; form_start('auth/verify','stack-form',true); echo '<label>کد ۶ رقمی<input inputmode="numeric" dir="ltr" name="code" required pattern="[0-9۰-۹]{6}" autocomplete="one-time-code"></label><button class="btn btn-primary">تأیید و ورود</button></form>'; form_start('auth/resend','stack-form'); echo '<button class="btn btn-outline">ارسال دوباره کد</button></form>'; linkto('register','ویرایش شماره ←','inline-link'); echo '</section></div></main>'; foot_page();
}
