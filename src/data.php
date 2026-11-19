<?php
declare(strict_types=1);

const COMMERCE_ENABLED = true;
// SMS OTP is off until the SMS.ir account is ready; registration then creates the account at once
// and the phone stays unverified (users.phone_verified_at) for a later verification pass.
const SMS_VERIFICATION_ENABLED = false;
// The flagship course is sold on its own, independent of any plan. The price
// lives here so the sales page, the cart and the order row all read one value.
const COURSE_PRICES = ['ai-foundations'=>4900000];
// The flagship course slug. It is no longer free: access needs a purchase or a
// plan tier, so nothing may treat this slug as an automatic grant.
const FREE_COURSE_SLUG = 'ai-foundations';
const FREE_COURSE_TITLE = 'مقدمه‌ای بر هوش مصنوعی برای مبتدیان';

// Single source of truth for plan pricing, entitlements and quotas.
// Both the pricing pages and the server-side guards read from here; never
// repeat a price or a limit anywhere else.
//
// `quotas` holds every numeric ceiling the server enforces. `features` below
// is the same table the pricing pages show, expressed as capability levels so
// the server checks exactly what the plan table promises:
//   level  values: none < basic < limited < full, compared with
//          entitlement_feature() in src/entitlements.php.
//   run_per_5h: Python command runs allowed per rolling 5-hour window.
const WORKSPACE_WINDOW_SECONDS = 5*3600;
const PLANS = [
    'free' => ['name'=>'رایگان','price'=>0,'annual'=>0,'rank'=>0,'projects'=>1,'nova'=>0,'tag'=>'برای شروع','summary'=>'شروع واقعی با دورهٔ مقدماتی و پروژه‌های عمومی Noventix',
        'features'=>['دورهٔ مقدماتی هوش مصنوعی','پروژه‌های عمومی و واژه‌نامه','انجمن و پروفایل مهارتی','میزکار خصوصی و ذخیرهٔ پروژه'],
        'quotas'=>['projects'=>1,'ram_mb'=>128,'file_mb'=>2,'project_mb'=>10,'storage_mb'=>20,'exec_seconds'=>5,'cpu_millis'=>1000,'concurrent_runs'=>1,'run_per_5h'=>10,'run_history'=>20,'run_history_mb'=>8],
        'workspace'=>['editor'=>'basic','terminal'=>false,'execution'=>false,'history'=>false,'multi_file'=>false],
        'features'=>['editor'=>'basic','execution'=>'limited','output'=>'full','errors'=>'basic','files'=>'limited','multi_file'=>'none','folders'=>'basic','terminal'=>'none','dependencies'=>'limited','workspace_save'=>'basic','run_history'=>'limited','concurrency'=>'none',
            'project_create'=>'limited','project_manage'=>'basic','project_organize'=>'limited','project_categories'=>'basic','file_storage'=>'limited','project_notes'=>'limited','project_status'=>'basic','project_priority'=>'none','project_tasks'=>'limited','project_archive'=>'limited','project_history'=>'none','project_restore'=>'none','active_projects'=>'limited'],
        'sla_hours'=>0,'nova'=>0,
        'limits'=>[['پروژهٔ فعال','۱ پروژه'],['حافظهٔ هر اجرا','۱۲۸ مگابایت'],['حجم هر فایل','۲ مگابایت'],['فضای هر پروژه','۱۰ مگابایت'],['زمان اجرا','۵ ثانیه'],['پشتیبانی','راهنمای عمومی']]],
    'bronze' => ['name'=>'برنزی','price'=>2500000,'annual'=>25500000,'rank'=>1,'projects'=>3,'nova'=>0,'tag'=>'پایهٔ حرفه‌ای','summary'=>'پروژه‌های مقدماتی پایتون و شروع تمرین واقعی با ارزیابی خودکار',
        'features'=>['همهٔ امکانات رایگان','پروژه‌های مقدماتی پایتون','ارزیابی خودکار پروژه‌ها','۳ پروژهٔ فعال هم‌زمان'],
        'quotas'=>['projects'=>3,'ram_mb'=>256,'file_mb'=>10,'project_mb'=>50,'storage_mb'=>100,'exec_seconds'=>10,'cpu_millis'=>1000,'concurrent_runs'=>1,'run_per_5h'=>60,'run_history'=>60,'run_history_mb'=>16],
        'workspace'=>['editor'=>'standard','terminal'=>false,'execution'=>true,'history'=>false,'multi_file'=>true],
        'features'=>['editor'=>'full','execution'=>'full','output'=>'full','errors'=>'full','files'=>'full','multi_file'=>'limited','folders'=>'full','terminal'=>'none','dependencies'=>'limited','workspace_save'=>'full','run_history'=>'limited','concurrency'=>'none',
            'project_create'=>'full','project_manage'=>'full','project_organize'=>'full','project_categories'=>'full','file_storage'=>'full','project_notes'=>'full','project_status'=>'full','project_priority'=>'limited','project_tasks'=>'full','project_archive'=>'full','project_history'=>'none','project_restore'=>'none','active_projects'=>'full'],
        'sla_hours'=>72,'nova'=>0,
        'limits'=>[['پروژهٔ فعال','۳ پروژه'],['حافظهٔ هر اجرا','۲۵۶ مگابایت'],['حجم هر فایل','۱۰ مگابایت'],['فضای هر پروژه','۵۰ مگابایت'],['زمان اجرا','۱۰ ثانیه'],['پاسخ اولیهٔ پشتیبانی','۷۲ ساعت کاری']]],
    'silver' => ['name'=>'نقره‌ای','price'=>4500000,'annual'=>45900000,'rank'=>2,'projects'=>10,'nova'=>0,'tag'=>'تمرین جدی','summary'=>'پروژه‌های متوسط پایتون و پردازش داده با ترمینال محدود',
        'features'=>['همهٔ امکانات برنزی','پروژه‌های متوسط پایتون و داده','ترمینال محدود در میزکار','۱۰ پروژهٔ فعال هم‌زمان','دسترسی به دریچه'],
        'quotas'=>['projects'=>10,'ram_mb'=>512,'file_mb'=>25,'project_mb'=>200,'storage_mb'=>500,'exec_seconds'=>20,'cpu_millis'=>1000,'concurrent_runs'=>2,'run_per_5h'=>200,'run_history'=>150,'run_history_mb'=>32],
        'workspace'=>['editor'=>'extended','terminal'=>true,'execution'=>true,'history'=>false,'multi_file'=>true],
        'features'=>['editor'=>'full','execution'=>'full','output'=>'full','errors'=>'full','files'=>'full','multi_file'=>'full','folders'=>'full','terminal'=>'limited','dependencies'=>'full','workspace_save'=>'full','run_history'=>'full','concurrency'=>'limited',
            'project_create'=>'full','project_manage'=>'full','project_organize'=>'full','project_categories'=>'full','file_storage'=>'full','project_notes'=>'full','project_status'=>'full','project_priority'=>'full','project_tasks'=>'full','project_archive'=>'full','project_history'=>'limited','project_restore'=>'limited','active_projects'=>'full'],
        'sla_hours'=>48,'nova'=>0,
        'limits'=>[['پروژهٔ فعال','۱۰ پروژه'],['حافظهٔ هر اجرا','۵۱۲ مگابایت'],['حجم هر فایل','۲۵ مگابایت'],['فضای هر پروژه','۲۰۰ مگابایت'],['زمان اجرا','۲۰ ثانیه'],['پاسخ اولیهٔ پشتیبانی','۴۸ ساعت کاری']]],
    'gold' => ['name'=>'طلایی','price'=>7500000,'annual'=>76500000,'rank'=>3,'projects'=>25,'nova'=>0,'tag'=>'پیشنهاد ما','summary'=>'پروژه‌های پیشرفتهٔ پایتون و یادگیری ماشین با تحلیل پیشرفت',
        'features'=>['همهٔ امکانات نقره‌ای','پروژه‌های پیشرفته و یادگیری ماشین','ترمینال کامل میزکار','تحلیل پیشرفت و گزارش‌ها','۲۵ پروژهٔ فعال هم‌زمان'],
        'quotas'=>['projects'=>25,'ram_mb'=>1024,'file_mb'=>50,'project_mb'=>500,'storage_mb'=>2000,'exec_seconds'=>40,'cpu_millis'=>2000,'concurrent_runs'=>2,'run_per_5h'=>600,'run_history'=>400,'run_history_mb'=>64],
        'workspace'=>['editor'=>'professional','terminal'=>true,'execution'=>true,'history'=>true,'multi_file'=>true],
        'features'=>['editor'=>'full','execution'=>'full','output'=>'full','errors'=>'full','files'=>'full','multi_file'=>'full','folders'=>'full','terminal'=>'full','dependencies'=>'full','workspace_save'=>'full','run_history'=>'full','concurrency'=>'limited',
            'project_create'=>'full','project_manage'=>'full','project_organize'=>'full','project_categories'=>'full','file_storage'=>'full','project_notes'=>'full','project_status'=>'full','project_priority'=>'full','project_tasks'=>'full','project_archive'=>'full','project_history'=>'full','project_restore'=>'full','active_projects'=>'full'],
        'sla_hours'=>24,'nova'=>0,
        'limits'=>[['پروژهٔ فعال','۲۵ پروژه'],['حافظهٔ هر اجرا','۱۰۲۴ مگابایت'],['حجم هر فایل','۵۰ مگابایت'],['فضای هر پروژه','۵۰۰ مگابایت'],['زمان اجرا','۴۰ ثانیه'],['پاسخ اولیهٔ پشتیبانی','۲۴ ساعت کاری']]],
    'titanium' => ['name'=>'تیتانیومی','price'=>12500000,'annual'=>127500000,'rank'=>4,'projects'=>50,'nova'=>0,'tag'=>'حرفه‌ای','summary'=>'پروژه‌های تخصصی هوش مصنوعی با بیشترین منابع و تحلیل شکاف مهارت',
        'features'=>['همهٔ امکانات طلایی','پروژه‌های تخصصی هوش مصنوعی','بیشترین منابع اجرا','تحلیل شکاف مهارت','۵۰ پروژهٔ فعال هم‌زمان'],
        'quotas'=>['projects'=>50,'ram_mb'=>2048,'file_mb'=>100,'project_mb'=>1024,'storage_mb'=>5000,'exec_seconds'=>60,'cpu_millis'=>2000,'concurrent_runs'=>4,'run_per_5h'=>2000,'run_history'=>1000,'run_history_mb'=>128],
        'workspace'=>['editor'=>'professional','terminal'=>true,'execution'=>true,'history'=>true,'multi_file'=>true],
        'features'=>['editor'=>'full','execution'=>'full','output'=>'full','errors'=>'full','files'=>'full','multi_file'=>'full','folders'=>'full','terminal'=>'full','dependencies'=>'full','workspace_save'=>'full','run_history'=>'full','concurrency'=>'full',
            'project_create'=>'full','project_manage'=>'full','project_organize'=>'full','project_categories'=>'full','file_storage'=>'full','project_notes'=>'full','project_status'=>'full','project_priority'=>'full','project_tasks'=>'full','project_archive'=>'full','project_history'=>'full','project_restore'=>'full','active_projects'=>'full'],
        'sla_hours'=>8,'nova'=>0,
        'limits'=>[['پروژهٔ فعال','۵۰ پروژه'],['حافظهٔ هر اجرا','۲۰۴۸ مگابایت'],['حجم هر فایل','۱۰۰ مگابایت'],['فضای هر پروژه','۱ گیگابایت'],['زمان اجرا','۶۰ ثانیه'],['پاسخ اولیهٔ پشتیبانی','۸ ساعت کاری']]],
];

// Course entitlements are independent of subscriptions. A course's tier is the
// minimum plan that unlocks it; a purchased course stays unlocked regardless.
const COURSE_TIERS = [
    'python-foundations'=>'free',
    'data-analysis'=>'bronze',
    'ml-basics'=>'bronze',
    'nlp-practice'=>'silver',
    'deep-learning'=>'gold',
    'api-deployment'=>'gold',
];

// Default minimum plan for each catalog project. The administrator can override
// any entry per project; this is only the value used when one is first created.
const PROJECT_TIERS = [
    // Machine Learning 0-5: introductory
    0=>'gold', 1=>'gold', 2=>'gold', 3=>'gold', 4=>'gold', 5=>'gold',
    // Machine Learning 6-11: advanced
    6=>'titanium', 7=>'titanium', 8=>'titanium', 9=>'titanium', 10=>'titanium', 11=>'titanium',
    // Python 12-25: from zero
    12=>'free', 13=>'free', 14=>'free', 15=>'free', 16=>'free', 17=>'free',
    18=>'free', 19=>'free', 20=>'free', 21=>'free', 22=>'free', 23=>'free',
    24=>'free', 25=>'free',
    // Python 26-37: beginner practical
    26=>'bronze', 27=>'bronze', 28=>'bronze', 29=>'bronze', 30=>'bronze', 31=>'bronze',
    32=>'bronze', 33=>'bronze', 34=>'bronze', 35=>'bronze', 36=>'bronze', 37=>'bronze',
    // Python 38-47: intermediate data processing
    38=>'silver', 39=>'silver', 40=>'silver', 41=>'silver', 42=>'silver',
    43=>'silver', 44=>'silver', 45=>'silver', 46=>'silver', 47=>'silver',
];

const ACTIVITY_WEEKS = [3,5,2,6,4,7,5,8,6,9,4,7];
const ACTIVITY_LABELS = ['شنبه','یک‌شنبه','دوشنبه','سه‌شنبه','چهارشنبه','پنج‌شنبه','جمعه'];
const ACTIVITY_KINDS = [
    ['runs','اجرای کد','کل اجراهای ثبت‌شده در میزکار'],
    ['solved','چالش حل‌شده','چالش‌هایی که به آن‌ها پاسخ دادی'],
    ['reviews','بازبینی کد','بازبینی‌های انجام‌شده روی کد تو'],
    ['terminal_runs','فرمان ترمینال','فرمان‌هایی که در ترمینال اجرا کردی'],
];

// Comparison rows are generated from PLANS so a price or quota can never
// disagree between the plan cards and this table.
const COMPARISON = [
    'قیمت ماهانه'=>['رایگان','۲٬۵۰۰٬۰۰۰ تومان','۴٬۵۰۰٬۰۰۰ تومان','۷٬۵۰۰٬۰۰۰ تومان','۱۲٬۵۰۰٬۰۰۰ تومان'],
    'مدیریت حساب کاربری'=>['دارد','دارد','دارد','دارد','دارد'],
    'مدیریت امنیت حساب'=>['دارد','دارد','دارد','دارد','دارد'],
    'پروفایل مهارتی پایه'=>['دارد','دارد','دارد','دارد','دارد'],
    'پروفایل مهارتی پیشرفته'=>['ندارد','ندارد','دارد','دارد','دارد'],
    'دوره‌های رایگان'=>['دارد','دارد','دارد','دارد','دارد'],
    'دوره‌های پولی با خرید مستقل'=>['دارد','دارد','دارد','دارد','دارد'],
    'مقالات آموزشی پایه'=>['دارد','دارد','دارد','دارد','دارد'],
    'مقالات آموزشی پیشرفته'=>['ندارد','محدود','دارد','دارد','دارد'],
    'واژه‌نامه پایه'=>['دارد','دارد','دارد','دارد','دارد'],
    'واژه‌نامه پیشرفته'=>['ندارد','محدود','دارد','دارد','دارد'],
    'آزمون جلسات و قفل مرحله‌ای'=>['دارد','دارد','دارد','دارد','دارد'],
    'تاریخچه تلاش و نتایج آزمون'=>['دارد','دارد','دارد','دارد','دارد'],
    'پیشرفت دوره‌ها'=>['دارد','دارد','دارد','دارد','دارد'],
    'پروژه‌های مقدماتی'=>['دارد','دارد','دارد','دارد','دارد'],
    'پروژه‌های متوسط'=>['ندارد','ندارد','دارد','دارد','دارد'],
    'پروژه‌های پیشرفته'=>['ندارد','ندارد','ندارد','دارد','دارد'],
    'پروژه‌های تخصصی'=>['ندارد','ندارد','ندارد','ندارد','دارد'],
    'ویرایشگر کد'=>['پایه','استاندارد','توسعه‌یافته','حرفه‌ای','حرفه‌ای'],
    'مدیریت فایل و پوشه'=>['دارد','دارد','دارد','دارد','دارد'],
    'ذخیرهٔ خودکار'=>['دارد','دارد','دارد','دارد','دارد'],
    'اجرای امن کد'=>['ندارد','دارد','دارد','دارد','دارد'],
    'ترمینال میزکار'=>['ندارد','ندارد','محدود','کامل','کامل'],
    'تاریخچه و بازیابی نسخه‌ها'=>['ندارد','ندارد','ندارد','دارد','دارد'],
    'پروژهٔ فعال'=>['۱','۳','۱۰','۲۵','۵۰'],
    'حافظهٔ هر اجرا'=>['۱۲۸ مگابایت','۲۵۶ مگابایت','۵۱۲ مگابایت','۱۰۲۴ مگابایت','۲۰۴۸ مگابایت'],
    'حجم هر فایل'=>['۲ مگابایت','۱۰ مگابایت','۲۵ مگابایت','۵۰ مگابایت','۱۰۰ مگابایت'],
    'فضای هر پروژه'=>['۱۰ مگابایت','۵۰ مگابایت','۲۰۰ مگابایت','۵۰۰ مگابایت','۱ گیگابایت'],
    'فضای ذخیره‌سازی'=>['۲۰ مگابایت','۱۰۰ مگابایت','۵۰۰ مگابایت','۲۰۰۰ مگابایت','۵۰۰۰ مگابایت'],
    'زمان اجرا'=>['۵ ثانیه','۱۰ ثانیه','۲۰ ثانیه','۴۰ ثانیه','۶۰ ثانیه'],
    'تیکت پشتیبانی'=>['دارد','دارد','دارد','دارد','دارد'],
    'اولویت تیکت'=>['عادی','عادی','بالا','بالا','بالاترین'],
    'پاسخ اولیهٔ پشتیبانی'=>['راهنمای عمومی','۷۲ ساعت کاری','۴۸ ساعت کاری','۲۴ ساعت کاری','۸ ساعت کاری'],
    'پشتیبانی اختصاصی'=>['ندارد','ندارد','ندارد','دارد','دارد'],
    'گزارش پیشرفت و فعالیت'=>['ندارد','ندارد','دارد','دارد','دارد'],
    'نشان‌های دستاورد'=>['دارد','دارد','دارد','دارد','دارد'],
    'گواهی تکمیل دوره'=>['ندارد','دارد','دارد','دارد','دارد'],
    'دریچه'=>['—','—','دارد','دارد','دارد'],
];

// Presentation order for the comparison table; every COMPARISON row must
// appear in exactly one group or the pricing table silently drops it.
const COMPARISON_GROUPS = [
    'حساب و آموزش'=>['قیمت ماهانه','مدیریت حساب کاربری','مدیریت امنیت حساب','پروفایل مهارتی پایه','پروفایل مهارتی پیشرفته','دوره‌های رایگان','دوره‌های پولی با خرید مستقل','مقالات آموزشی پایه','مقالات آموزشی پیشرفته','واژه‌نامه پایه','واژه‌نامه پیشرفته'],
    'آزمون و پیشرفت'=>['آزمون جلسات و قفل مرحله‌ای','تاریخچه تلاش و نتایج آزمون','پیشرفت دوره‌ها','گزارش پیشرفت و فعالیت','نشان‌های دستاورد','گواهی تکمیل دوره'],
    'میزکار و پروژه'=>['پروژه‌های مقدماتی','پروژه‌های متوسط','پروژه‌های پیشرفته','پروژه‌های تخصصی','ویرایشگر کد','مدیریت فایل و پوشه','ذخیرهٔ خودکار','اجرای امن کد','ترمینال میزکار','تاریخچه و بازیابی نسخه‌ها','پروژهٔ فعال'],
    'منابع'=>['حافظهٔ هر اجرا','حجم هر فایل','فضای هر پروژه','فضای ذخیره‌سازی','زمان اجرا'],
    'پشتیبانی'=>['تیکت پشتیبانی','اولویت تیکت','پاسخ اولیهٔ پشتیبانی','پشتیبانی اختصاصی'],
    'ویژه'=>['دریچه'],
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
