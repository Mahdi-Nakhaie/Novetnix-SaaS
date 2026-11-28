<?php
declare(strict_types=1);

const COMMERCE_ENABLED = true;
// SMS OTP is off until the SMS.ir account is ready; registration then creates the account at once
// and the phone stays unverified (users.phone_verified_at) for a later verification pass.
const SMS_VERIFICATION_ENABLED = false;
// The flagship course is sold on its own, independent of any plan. The price
// lives here so the sales page, the cart and the order row all read one value.
const COURSE_PRICES = ['ai-foundations'=>3490000];
// The flagship course slug. It is no longer free: access needs a purchase or a
// plan tier, so nothing may treat this slug as an automatic grant.
const FREE_COURSE_SLUG = 'ai-foundations';
const FREE_COURSE_TITLE = 'مقدمه‌ای بر هوش مصنوعی برای مبتدیان';

// Single source of truth for plan pricing, entitlements and quotas.
// Both the pricing pages and the server-side guards read from here; never
// repeat a price or a limit anywhere else.
//
// `quotas` holds every numeric ceiling the server enforces. `levels` is the
// same promise expressed as capability levels, so the server checks exactly
// what the plan table advertises:
//   level  values: none < basic < limited < full, compared with
//          entitlement_feature() in src/entitlements.php.
//   run_per_5h: Python command runs allowed per rolling 5-hour window.
const WORKSPACE_WINDOW_SECONDS = 5*3600;
// Billing period for a paid plan, in days. Every place that writes an
// `expires_at` reads this instead of repeating "30 days", and the plan API
// reports it, so the period is defined once in the backend.
const BILLING_PERIOD_DAYS = 30;
// The product sells exactly two plans: Free and Pro. The Pro ceiling follows the
// retired Titanium tier; the Free ceilings are the former Bronze ones so the
// entry plan is a little more open than it used to be. Each plan carries a
// short Persian feature list for its card (`features`) and a separate
// `levels` map for the capability levels the server enforces. Keeping them in
// different keys means the card never renders the levels array by mistake.
//
// No figure is stored twice. The project ceiling lives only in `quotas`, and
// the card, the comparison table and the server guard all read it through the
// helpers below, so changing a quota here changes every display of it.
const PLANS = [
    'free' => ['name'=>'رایگان','price'=>0,'rank'=>0,'tag'=>'برای شروع','summary'=>'شروع واقعی با پروژه‌های مقدماتی و ارزیابی خودکار',
        'features'=>['همهٔ مقاله‌های آموزشی و واژه‌نامه','دوره‌های رایگان','پروژه‌های عمومی Noventix'],
        'quotas'=>['projects'=>3,'ram_mb'=>256,'file_mb'=>10,'project_mb'=>50,'storage_mb'=>100,'exec_seconds'=>10,'cpu_millis'=>1000,'concurrent_runs'=>1,'run_per_5h'=>60,'run_history'=>60,'run_history_mb'=>16],
        'workspace'=>['editor'=>'standard','terminal'=>false,'execution'=>true,'history'=>false,'multi_file'=>true],
        'levels'=>['editor'=>'full','execution'=>'full','output'=>'full','errors'=>'full','files'=>'full','multi_file'=>'limited','folders'=>'full','terminal'=>'none','dependencies'=>'limited','workspace_save'=>'full','run_history'=>'limited','concurrency'=>'none',
            'project_create'=>'full','project_manage'=>'full','project_organize'=>'none','project_categories'=>'none','file_storage'=>'full','project_notes'=>'full','project_status'=>'full','project_priority'=>'limited','project_tasks'=>'full','project_archive'=>'full','project_history'=>'none','project_restore'=>'none','active_projects'=>'full'],
        'sla_hours'=>72],
    'pro' => ['name'=>'پرو','price'=>8990000,'rank'=>1,'tag'=>'پیشنهاد ما','summary'=>'دسترسی کامل به میزکار، پروژه‌های تخصصی و بیشترین منابع اجرا',
        'features'=>['همهٔ امکانات رایگان','ترمینال و تاریخچهٔ نسخه‌ها','پروژه‌های تخصصی هوش مصنوعی'],
        'quotas'=>['projects'=>50,'ram_mb'=>2048,'file_mb'=>100,'project_mb'=>1024,'storage_mb'=>5000,'exec_seconds'=>60,'cpu_millis'=>2000,'concurrent_runs'=>4,'run_per_5h'=>2000,'run_history'=>1000,'run_history_mb'=>128],
        'workspace'=>['editor'=>'professional','terminal'=>true,'execution'=>true,'history'=>true,'multi_file'=>true],
        'levels'=>['editor'=>'full','execution'=>'full','output'=>'full','errors'=>'full','files'=>'full','multi_file'=>'full','folders'=>'full','terminal'=>'full','dependencies'=>'full','workspace_save'=>'full','run_history'=>'full','concurrency'=>'full',
            'project_create'=>'full','project_manage'=>'full','project_organize'=>'full','project_categories'=>'full','file_storage'=>'full','project_notes'=>'full','project_status'=>'full','project_priority'=>'full','project_tasks'=>'full','project_archive'=>'full','project_history'=>'full','project_restore'=>'full','active_projects'=>'full'],
        'sla_hours'=>8],
];

// --- Plan figures for display ----------------------------------------------
// Every number a page prints about a plan is produced here from PLANS. The
// helpers stay free of the view layer on purpose: data.php is loaded before
// it, and a test can read the table without rendering a page.
const PLAN_EDITOR_LABELS = ['standard'=>'استاندارد','professional'=>'حرفه‌ای'];
const PLAN_LEVEL_LABELS = ['none'=>'ندارد','basic'=>'دارد','limited'=>'محدود','full'=>'دارد'];
function plan_number(int|string $value): string {
    return strtr((string)$value,['0'=>'۰','1'=>'۱','2'=>'۲','3'=>'۳','4'=>'۴','5'=>'۵','6'=>'۶','7'=>'۷','8'=>'۸','9'=>'۹']);
}
function plan_toman(int $amount): string { return plan_number(number_format($amount,0,'.','٬')).' تومان'; }
// Sizes are printed in megabytes, except an exact whole number of gigabytes,
// which stays exact and reads better (1024 MB → ۱ گیگابایت).
function plan_size(int $mb): string {
    if ($mb>=1024 && $mb%1024===0) return plan_number(intdiv($mb,1024)).' گیگابایت';
    return plan_number($mb).' مگابایت';
}
// The paid period, written the way the product sells it: one month. If the
// configured period ever stops being a month the label follows the constant
// instead of silently calling thirty days "a month".
function plan_period_label(): string { return BILLING_PERIOD_DAYS===30 ? 'ماه' : plan_number(BILLING_PERIOD_DAYS).' روز'; }
function plan_period_phrase(): string { return BILLING_PERIOD_DAYS===30 ? 'یک‌ماهه' : plan_number(BILLING_PERIOD_DAYS).' روزه'; }
function plan_level_label(string $plan,string $feature): string {
    return PLAN_LEVEL_LABELS[PLANS[$plan]['levels'][$feature] ?? 'none'] ?? 'ندارد';
}
// What a plan card lists: its own short lines plus the project ceiling read
// from the quota, so the headline number and the guard cannot drift.
function plan_features(string $plan): array {
    $features=PLANS[$plan]['features'] ?? [];
    $features[]=plan_number((int)PLANS[$plan]['quotas']['projects']).' پروژهٔ فعال هم‌زمان';
    return $features;
}
// The exact ceilings a plan card prints, all from `quotas` and `sla_hours`.
function plan_limits(string $plan): array {
    $q=PLANS[$plan]['quotas'];
    return [
        ['پروژهٔ فعال',plan_number((int)$q['projects']).' پروژه'],
        ['حافظهٔ هر اجرا',plan_size((int)$q['ram_mb'])],
        ['حجم هر فایل',plan_size((int)$q['file_mb'])],
        ['فضای هر پروژه',plan_size((int)$q['project_mb'])],
        ['زمان اجرا',plan_number((int)$q['exec_seconds']).' ثانیه'],
        ['پاسخ اولیهٔ پشتیبانی',plan_number((int)PLANS[$plan]['sla_hours']).' ساعت کاری'],
    ];
}

// Course entitlements are independent of subscriptions: a subscription never
// unlocks a paid course, and a purchased course stays unlocked for good. These
// values are kept only for the plan-gated catalogue previews and for legacy
// rows; the purchase row in course_purchases is the real entitlement.
const COURSE_TIERS = [
    'python-foundations'=>'free',
    'data-analysis'=>'pro',
    'ml-basics'=>'pro',
    'nlp-practice'=>'pro',
    'deep-learning'=>'pro',
    'api-deployment'=>'pro',
];

// Default minimum plan for each catalog project. The administrator can override
// any entry per project; this is only the value used when one is first created.
const PROJECT_TIERS = [
    // Machine Learning 0-5: introductory
    0=>'pro', 1=>'pro', 2=>'pro', 3=>'pro', 4=>'pro', 5=>'pro',
    // Machine Learning 6-11: advanced
    6=>'pro', 7=>'pro', 8=>'pro', 9=>'pro', 10=>'pro', 11=>'pro',
    // Python 12-25: from zero
    12=>'free', 13=>'free', 14=>'free', 15=>'free', 16=>'free', 17=>'free',
    18=>'free', 19=>'free', 20=>'free', 21=>'free', 22=>'free', 23=>'free',
    24=>'free', 25=>'free',
    // Python 26-37: beginner practical
    26=>'pro', 27=>'pro', 28=>'pro', 29=>'pro', 30=>'pro', 31=>'pro',
    32=>'pro', 33=>'pro', 34=>'pro', 35=>'pro', 36=>'pro', 37=>'pro',
    // Python 38-47: intermediate data processing
    38=>'pro', 39=>'pro', 40=>'pro', 41=>'pro', 42=>'pro',
    43=>'pro', 44=>'pro', 45=>'pro', 46=>'pro', 47=>'pro',
];

const ACTIVITY_WEEKS = [3,5,2,6,4,7,5,8,6,9,4,7];
const ACTIVITY_LABELS = ['شنبه','یک‌شنبه','دوشنبه','سه‌شنبه','چهارشنبه','پنج‌شنبه','جمعه'];
const ACTIVITY_KINDS = [
    ['runs','اجرای کد','کل اجراهای ثبت‌شده در میزکار'],
    ['solved','چالش حل‌شده','چالش‌هایی که به آن‌ها پاسخ دادی'],
    ['reviews','بازبینی کد','بازبینی‌های انجام‌شده روی کد تو'],
    ['terminal_runs','فرمان ترمینال','فرمان‌هایی که در ترمینال اجرا کردی'],
];

// Comparison rows for the two-plan table. Each row is [Free, Pro].
//
// Only the rows whose value is a word ("دارد"/"ندارد"/"محدود") are written
// here. Every row that shows a figure — a price, a quota, a duration, a
// capability level — is generated from PLANS by comparison_derived_rows(),
// so the table cannot drift from the ceilings the server enforces and a plan
// change updates the table without a second edit. comparison_table() returns
// both halves and is what the pages render.
const COMPARISON = [
    // Learning & Courses
    'دوره‌های رایگان'=>['دارد','دارد'],
    'دوره‌های پولی (خرید مستقل)'=>['دارد','دارد'],
    'مقاله‌های آموزشی'=>['دارد','دارد'],
    'آزمون جلسات و قفل مرحله‌ای'=>['دارد','دارد'],
    'تاریخچهٔ تلاش و نتایج آزمون'=>['دارد','دارد'],
    // Technical Glossary. The whole published glossary is open on both plans:
    // the public glossary route applies no plan gate and Free's own feature
    // line promises "همهٔ مقاله‌های آموزشی و واژه‌نامه". The table says so
    // instead of advertising a Pro-only tier the backend never enforced.
    'واژه‌نامهٔ پایه'=>['دارد','دارد'],
    'واژه‌نامهٔ تخصصی'=>['دارد','دارد'],
    // Project Library. The catalogue tiers are set per project in
    // PROJECT_TIERS, not by a plan quota, so they stay written here.
    'پروژه‌های مقدماتی'=>['دارد','دارد'],
    'پروژه‌های متوسط'=>['ندارد','دارد'],
    'پروژه‌های پیشرفته'=>['ندارد','دارد'],
    'پروژه‌های تخصصی'=>['ندارد','دارد'],
    // Profile & Personalization
    'پروفایل مهارتی پایه'=>['دارد','دارد'],
    'پروفایل مهارتی پیشرفته'=>['ندارد','دارد'],
    // Productivity & Knowledge Management
    'گزارش پیشرفت و فعالیت'=>['ندارد','دارد'],
    'دریچه (محیط تمرین پیشرفته)'=>['ندارد','دارد'],
    // Achievements and course certificates are deliberately absent: neither is
    // implemented, and the comparison may only list what the product delivers.
    // Security & Account
    'مدیریت حساب کاربری'=>['دارد','دارد'],
    'مدیریت امنیت حساب'=>['دارد','دارد'],
    // Support
    'تیکت پشتیبانی'=>['دارد','دارد'],
];

// Every comparison row that carries a figure, generated from PLANS. A row here
// overrides the same label in COMPARISON, so a figure is never stored twice.
function comparison_derived_rows(): array {
    $pair=static fn(callable $cell): array => [$cell('free'),$cell('pro')];
    $quota=static fn(string $plan,string $key): int => (int)PLANS[$plan]['quotas'][$key];
    return [
        'قیمت ماهانه'=>$pair(static fn(string $p): string => PLANS[$p]['price'] ? plan_toman((int)PLANS[$p]['price']) : 'رایگان'),
        'پروژهٔ فعال'=>$pair(static fn(string $p): string => plan_number($quota($p,'projects')).' پروژه'),
        'ویرایشگر کد'=>$pair(static fn(string $p): string => PLAN_EDITOR_LABELS[PLANS[$p]['workspace']['editor']] ?? '—'),
        'اجرای کد'=>$pair(static fn(string $p): string => plan_level_label($p,'execution')),
        'ترمینال میزکار'=>$pair(static fn(string $p): string => PLANS[$p]['workspace']['terminal'] ? 'کامل' : 'ندارد'),
        'حافظهٔ هر اجرا'=>$pair(static fn(string $p): string => plan_size($quota($p,'ram_mb'))),
        'زمان اجرا'=>$pair(static fn(string $p): string => plan_number($quota($p,'exec_seconds')).' ثانیه'),
        'اجرای هم‌زمان'=>$pair(static fn(string $p): string => plan_number($quota($p,'concurrent_runs')).' اجرا'),
        'اجرا در هر ۵ ساعت'=>$pair(static fn(string $p): string => plan_number($quota($p,'run_per_5h')).' اجرا'),
        'مدیریت فایل و پوشه'=>$pair(static fn(string $p): string => plan_level_label($p,'files')),
        'ذخیرهٔ خودکار'=>$pair(static fn(string $p): string => plan_level_label($p,'workspace_save')),
        'چند فایلی در یک پروژه'=>$pair(static fn(string $p): string => plan_level_label($p,'multi_file')),
        'تاریخچه و بازیابی نسخه‌ها'=>$pair(static fn(string $p): string => plan_level_label($p,'project_history')),
        // Categories and tags are a Pro feature: the create/update/delete and
        // assign paths all go through project_category_require_paid().
        'دسته‌بندی و سازمان‌دهی پروژه'=>$pair(static fn(string $p): string => plan_level_label($p,'project_categories')),
        'حجم هر فایل'=>$pair(static fn(string $p): string => plan_size($quota($p,'file_mb'))),
        'فضای هر پروژه'=>$pair(static fn(string $p): string => plan_size($quota($p,'project_mb'))),
        'فضای ذخیره‌سازی'=>$pair(static fn(string $p): string => plan_size($quota($p,'storage_mb'))),
        'پاسخ اولیهٔ پشتیبانی'=>$pair(static fn(string $p): string => plan_number((int)PLANS[$p]['sla_hours']).' ساعت کاری'),
    ];
}
// The table a page renders: the written words plus every generated figure.
function comparison_table(): array {
    return array_merge(COMPARISON,comparison_derived_rows());
}
const COMPARISON_GROUPS = [
    'یادگیری و دوره‌ها'=>['قیمت ماهانه','دوره‌های رایگان','دوره‌های پولی (خرید مستقل)','مقاله‌های آموزشی','آزمون جلسات و قفل مرحله‌ای','تاریخچهٔ تلاش و نتایج آزمون'],
    'واژه‌نامهٔ تخصصی'=>['واژه‌نامهٔ پایه','واژه‌نامهٔ تخصصی'],
    'کتابخانهٔ پروژه'=>['پروژه‌های مقدماتی','پروژه‌های متوسط','پروژه‌های پیشرفته','پروژه‌های تخصصی','پروژهٔ فعال'],
    'محیط توسعهٔ پایتون'=>['ویرایشگر کد','اجرای کد','ترمینال میزکار','حافظهٔ هر اجرا','زمان اجرا','اجرای هم‌زمان','اجرا در هر ۵ ساعت'],
    'میزکار و مدیریت پروژه'=>['مدیریت فایل و پوشه','ذخیرهٔ خودکار','چند فایلی در یک پروژه','تاریخچه و بازیابی نسخه‌ها','دسته‌بندی و سازمان‌دهی پروژه','حجم هر فایل','فضای هر پروژه','فضای ذخیره‌سازی'],
    'پروفایل و شخصی‌سازی'=>['پروفایل مهارتی پایه','پروفایل مهارتی پیشرفته'],
    'بهره‌وری و مدیریت دانش'=>['گزارش پیشرفت و فعالیت','دریچه (محیط تمرین پیشرفته)'],
    'امنیت و حساب'=>['مدیریت حساب کاربری','مدیریت امنیت حساب'],
    'پشتیبانی'=>['تیکت پشتیبانی','پاسخ اولیهٔ پشتیبانی'],
];

const COURSES = [
    'python-foundations'=>['title'=>'پایتون برای حل مسئله','topic'=>'Python','level'=>'مقدماتی','minutes'=>18,'intro'=>'از متغیرها و ساختارهای کنترلی تا نوشتن تابع‌هایی که واقعاً به کار می‌آیند.','sections'=>[
        ['مسئله را به گام‌های کوچک تقسیم کن','قبل از نوشتن کد، ورودی و خروجی را روی کاغذ مشخص کن. برای مسئله محاسبه میانگین فروش، ورودی یک فهرست عدد و خروجی یک عدد است. حالا موارد مرزی مثل فهرست خالی را هم در نظر بگیر.'],
        ['از تابع‌های کوچک شروع کن','هر تابع باید یک مسئولیت روشن داشته باشد. با تابع محاسبه مجموع آغاز کن و بعد تعداد داده‌ها را برای محاسبه میانگین به کار ببر. نام‌های گویا و آزمون روی داده‌های کوچک، خطا را زودتر آشکار می‌کنند.'],
        ['تمرین انتقال','همین الگو را برای محاسبه میانگین نمره‌ها به کار بگیر. کدام بخش راه‌حل ثابت ماند و کدام بخش به مسئله جدید وابسته بود؟'],
    ]],
    'data-analysis'=>['title'=>'تحلیل داده با پایتون و Pandas','topic'=>'Data Science','level'=>'متوسط','minutes'=>24,'intro'=>'یاد بگیر داده خام را پاک‌سازی کنی، الگوها را ببینی و نتیجه را بدون اغراق گزارش دهی.','sections'=>[
        ['از سؤال شروع کن، نه نمودار','قبل از تحلیل، پرسش قابل‌اندازه‌گیری تعریف کن: آیا نرخ بازگشت مشتری بین ماه‌ها تغییر کرده است؟ ستون‌ها، واحد اندازه‌گیری و تعریف مشتری بازگشتی را مشخص کن.'],
        ['کیفیت داده را بررسی کن','مقادیر گمشده، رکوردهای تکراری و نوع ستون‌ها را بررسی کن. حذف ردیف‌ها همیشه پاسخ درست نیست؛ اثر تصمیم خود را بر نتیجه ثبت کن.'],
        ['نتیجه را مسئولانه تفسیر کن','همبستگی به‌تنهایی نشانه علیت نیست. نمودار را با بازه زمانی، تعداد نمونه و محدودیت‌های داده همراه کن.'],
    ]],
    'ml-basics'=>['title'=>'یادگیری ماشین از مسئله تا ارزیابی','topic'=>'Machine Learning','level'=>'متوسط','minutes'=>28,'intro'=>'مدل خوب فقط دقت بالا ندارد؛ باید در برابر داده جدید هم قابل اعتماد باشد.','sections'=>[
        ['مسئله و معیار موفقیت','برای پیش‌بینی ریزش مشتری، ابتدا تعریف ریزش و هزینه خطای مثبت و منفی را تعیین کن. Accuracy همیشه معیار کافی نیست.'],
        ['جلوگیری از نشت داده','داده‌های آموزش و آزمون را پیش از هر تبدیل وابسته به داده جدا کن. میانگین‌گیری و مقیاس‌بندی باید فقط بر داده آموزش یاد گرفته شوند.'],
        ['از baseline عبور کن','یک مدل ساده را به عنوان خط پایه نگه دار، سپس با اعتبارسنجی و بررسی خطا تصمیم بگیر پیچیدگی بیشتر واقعاً ارزش دارد یا نه.'],
    ]],
    'deep-learning'=>['title'=>'شبکه‌های عصبی و یادگیری عمیق','topic'=>'Deep Learning','level'=>'پیشرفته','minutes'=>32,'intro'=>'معماری شبکه را با داده و هدف یادگیری هماهنگ کن، نه با مد روز.','sections'=>[
        ['بازنمایی داده','تصاویر، متن و داده‌های جدولی ساختار یکسان ندارند. پیش‌پردازش و اندازه ورودی را متناسب با مسئله انتخاب کن.'],
        ['آموزش و تعمیم','روند خطای آموزش و اعتبارسنجی را کنار هم ببین. اختلاف زیاد می‌تواند نشانه بیش‌برازش باشد؛ تنظیم منظم‌سازی و داده بیشتر را ارزیابی کن.'],
        ['تحلیل شکست','چند نمونه اشتباه را دستی بررسی کن. خطای برچسب، کمبود داده و تغییر توزیع هر کدام راه‌حل متفاوتی دارند.'],
    ]],
    'nlp-practice'=>['title'=>'پردازش متن فارسی در عمل','topic'=>'NLP','level'=>'متوسط','minutes'=>22,'intro'=>'از نرمال‌سازی متن فارسی تا ارزیابی یک دسته‌بند قابل استفاده.','sections'=>[
        ['داده فارسی را جدی بگیر','نیم‌فاصله، حروف عربی و فارسی و املاهای متفاوت، نتیجه جست‌وجو و مدل را تغییر می‌دهند. قاعده نرمال‌سازی را پیش از آزمایش مشخص کن.'],
        ['دسته‌بندی را با baseline آغاز کن','با یک مدل ساده مبتنی بر بردار واژه شروع کن و خطاهای هر کلاس را جداگانه بسنج.'],
        ['ارزیابی منصفانه','نمونه‌های تکراری یا متعلق به یک کاربر را بین آموزش و آزمون پخش نکن؛ این کار کیفیت را غیرواقعی نشان می‌دهد.'],
    ]],
    'api-deployment'=>['title'=>'ارائه مدل با FastAPI','topic'=>'MLOps','level'=>'پیشرفته','minutes'=>26,'intro'=>'مدل یادگیری ماشین را به یک سرویس با ورودی معتبر و خروجی قابل پیگیری تبدیل کن.','sections'=>[
        ['قرارداد API','طرح ورودی، خطاهای قابل انتظار و نسخه مدل را پیش از پیاده‌سازی مستند کن.'],
        ['مرز آموزش و سرویس‌دهی','تبدیل داده در زمان پیش‌بینی باید با زمان آموزش یکسان باشد؛ pipeline را همراه مدل نگه دار.'],
        ['پایش پس از انتشار','تاخیر پاسخ و تغییر توزیع ورودی را پایش کن. عملکرد خوب روی داده آزمون، تضمین عملکرد آینده نیست.'],
    ]],
];

define('PROJECTS', json_decode(file_get_contents(dirname(__DIR__).'/curriculum/catalog.json'),true,512,JSON_THROW_ON_ERROR));
const LEGACY_PROJECTS = [
    ['title'=>'تحلیل فروش یک فروشگاه آنلاین','topic'=>'Data Science','level'=>'مقدماتی','description'=>'از داده‌های تراکنش، روند فروش و محصولات پرفروش را استخراج و با نمودار روایت کن.','skills'=>'Python · Pandas · Visualization'],
    ['title'=>'پیش‌بینی ریزش مشتری','topic'=>'Machine Learning','level'=>'متوسط','description'=>'یک مسئله دسته‌بندی واقعی را با داده نامتوازن، baseline و معیارهای درست حل کن.','skills'=>'Scikit-learn · Classification · Metrics'],
    ['title'=>'دسته‌بندی احساسات متن فارسی','topic'=>'NLP','level'=>'متوسط','description'=>'متن‌های فارسی را نرمال‌سازی کن و یک مدل تحلیل احساسات بساز.','skills'=>'Python · NLP · Evaluation'],
    ['title'=>'تشخیص تصویر با شبکه عصبی','topic'=>'Deep Learning','level'=>'پیشرفته','description'=>'یک مدل تصویری آموزش بده و خطاهای آن را با نمونه‌های واقعی تحلیل کن.','skills'=>'PyTorch · CNN · Data augmentation'],
    ['title'=>'داشبورد شاخص‌های داده','topic'=>'Data Science','level'=>'متوسط','description'=>'شاخص‌های کلیدی را از داده خام به یک گزارش قابل تصمیم‌گیری تبدیل کن.','skills'=>'Pandas · SQL · Dashboard'],
    ['title'=>'پیش‌بینی تقاضا در طول زمان','topic'=>'Machine Learning','level'=>'پیشرفته','description'=>'با تقسیم زمانی درست و جلوگیری از نشت داده، روند تقاضا را پیش‌بینی کن.','skills'=>'Time series · Validation · Python'],
    ['title'=>'سرویس پیش‌بینی با FastAPI','topic'=>'MLOps','level'=>'پیشرفته','description'=>'مدل آموزش‌دیده را در قالب API قابل استفاده با اعتبارسنجی ورودی عرضه کن.','skills'=>'FastAPI · Python · Deployment'],
    ['title'=>'سیستم پیشنهاد مقاله','topic'=>'Machine Learning','level'=>'متوسط','description'=>'برای کاربران با علایق مختلف مقاله‌های مرتبط پیشنهاد بده و کیفیت آن را بسنج.','skills'=>'Recommendations · Ranking · Python'],
    ['title'=>'تحلیل بازخورد کاربران','topic'=>'NLP','level'=>'مقدماتی','description'=>'موضوع‌های پرتکرار در بازخوردهای متنی را استخراج و دسته‌بندی کن.','skills'=>'Text mining · Pandas · Python'],
];

const CHALLENGES = [
    ['kind'=>'Daily Challenge','title'=>'یک تابع برای محاسبه تخفیف با مدیریت ورودی خالی بنویس','xp'=>40,'topic'=>'Python'],
    ['kind'=>'Daily Challenge','title'=>'داده گم‌شده را با Pandas پاک‌سازی و مستند کن','xp'=>50,'topic'=>'Data Science'],
    ['kind'=>'Daily Challenge','title'=>'میانگین متحرک یک سری زمانی را با NumPy حساب کن','xp'=>60,'topic'=>'Data Science'],
    ['kind'=>'Weekly Challenge','title'=>'مدل دسته‌بندی ریزش مشتری را با داده نامتوازن آموزش بده','xp'=>250,'topic'=>'Machine Learning'],
    ['kind'=>'Weekly Challenge','title'=>'معیار ارزیابی مدل را متناسب با هزینه خطا انتخاب کن','xp'=>200,'topic'=>'Machine Learning'],
    ['kind'=>'Weekly Challenge','title'=>'یک شبکه عصبی ساده برای داده جدولی بساز و آموزش بده','xp'=>260,'topic'=>'Deep Learning'],
    ['kind'=>'Weekly Challenge','title'=>'بیش‌برازش را با تنظیم و اعتبارسنجی کاهش بده','xp'=>240,'topic'=>'Deep Learning'],
    ['kind'=>'Learning Quest','title'=>'متن فارسی را نرمال‌سازی و یک دسته‌بند احساسات بساز','xp'=>150,'topic'=>'NLP'],
    ['kind'=>'Learning Quest','title'=>'یک مدل یادگیری عمیق را با معیار روشن ارزیابی کن','xp'=>180,'topic'=>'AI'],
];

const BADGES = [
    ['title'=>'Python Explorer','icon'=>'🐍','need'=>'۶۸٪ مسیر پایتون'],
    ['title'=>'Day Streak ۷','icon'=>'🔥','need'=>'۷ روز پیوسته'],
    ['title'=>'Data Cleaner','icon'=>'🧹','need'=>'اولین پاک‌سازی داده'],
    ['title'=>'AI Curious','icon'=>'🤖','need'=>'شروع مسیر هوش مصنوعی'],
    ['title'=>'First Project','icon'=>'⭐','need'=>'تحویل اولین پروژه'],
    ['title'=>'Model Trainer','icon'=>'🏅','need'=>'آموزش اولین مدل یادگیری ماشین'],
];

const TRACKS = [
    ['name'=>'Python','percent'=>68],['name'=>'Data Science','percent'=>46],['name'=>'Machine Learning','percent'=>34],['name'=>'Deep Learning','percent'=>24],['name'=>'AI','percent'=>18],
];

const ANNOUNCEMENTS = [
    ['title'=>'تست‌های API تو آماده بررسی است.','body'=>'پس از اجرای تست‌ها، نتیجه را در تب پروژه‌ها ببین و خطاهای باقی‌مانده را برطرف کن.','ago'=>'۱ ساعت پیش'],
    ['title'=>'تبریک! ۵۰ XP برای تکمیل درس دریافت کردی.','body'=>'مسیر پایتون را ادامه بده تا نشان Python Explorer را فعال کنی.','ago'=>'۳ ساعت پیش'],
    ['title'=>'یک پاسخ جدید برای پست Community تو ثبت شد.','body'=>'گفت‌وگو را در انجمن دنبال کن و اگر پاسخ کامل نبود، سؤال دقیق‌تری بپرس.','ago'=>'دیروز'],
];

const CONTENT_ITEMS = [
    ['title'=>'راهنمای شروع FastAPI','kind'=>'مقاله','status'=>'منتشرشده'],
    ['title'=>'صفحه معرفی پروژه‌ها','kind'=>'صفحه','status'=>'منتشرشده'],
    ['title'=>'راهنمای Nova AI','kind'=>'مقاله','status'=>'پیش‌نویس'],
];

const SETTINGS_GROUPS = [
    ['title'=>'امنیت سیستم','hint'=>'مدیریت تنظیمات مرتبط','key'=>'security'],
    ['title'=>'اتصال حساب‌ها','hint'=>'مدیریت تنظیمات مرتبط','key'=>'accounts'],
    ['title'=>'اعلان‌های سراسری','hint'=>'مدیریت تنظیمات مرتبط','key'=>'notifications'],
    ['title'=>'تنظیمات سیستم','hint'=>'مدیریت تنظیمات مرتبط','key'=>'system'],
];

const TICKET_PRIORITIES = ['کم','متوسط','زیاد','بحرانی'];
