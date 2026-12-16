<?php
declare(strict_types=1);
// The logger loads first: everything below may report a failure through it, and
// it depends on nothing but the filesystem.
require_once __DIR__.'/logger.php';
require_once __DIR__.'/data.php';
require_once dirname(__DIR__).'/database/connection.php';
require_once __DIR__.'/auth.php';
require_once __DIR__.'/entitlements.php';
require_once __DIR__.'/editor_capabilities.php';
require_once __DIR__.'/exam.php';
require_once __DIR__.'/workspace.php';
require_once __DIR__.'/editor_tools.php';
require_once __DIR__.'/project_categories.php';
require_once __DIR__.'/project_productivity.php';
require_once __DIR__.'/darycheh.php';
require_once __DIR__.'/darycheh_admin.php';
require_once __DIR__.'/learning_projects.php';
require_once __DIR__.'/learning_project_views.php';
require_once __DIR__.'/payments.php';
require_once __DIR__.'/seo.php';
require_once __DIR__.'/course_admin.php';
require_once __DIR__.'/lesson_video.php';
// The level curve loads before the skill profile, which names its shipped
// thresholds as a constant.
require_once __DIR__.'/levels.php';
require_once __DIR__.'/skill_profile.php';
// XP, its ledger, the achievement catalogue and the notification feed. Loaded
// here because the header, the profile page and the progress page all read it.
require_once __DIR__.'/gamification.php';
// Task 02: the gamification event engine. A module records a verified fact and
// the engine deduplicates it; what the fact is worth is decided elsewhere, so
// these load before any reward module and depend on nothing above them.
require_once __DIR__.'/gamification_events.php';
require_once __DIR__.'/gamification_engine.php';
// Task 03: the level curve and the XP domain. The curve is loaded before
// skill_profile.php, which delegates to it, and the XP domain registers the
// first real handler on the event engine.
require_once __DIR__.'/xp.php';
xp_register_handlers();
// Badges attach to the same engine after XP, so the award order is XP first and
// badges second. Registration is driven by the active definitions, which is why
// a type with no badge keeps its existing handler set (and its `no_handler`
// meaning) untouched.
require_once __DIR__.'/badges.php';
badge_register_handlers();
// The medal module is separate on purpose: it imports nothing from badges and
// reads no XP or NEXA. Its writer is the assignment service in medals.php,
// reached from trusted backend code and the operator CLI.
require_once __DIR__.'/medals.php';
// Task 05: the automatic Skill Medal engine. It reads only verified evidence
// (project completion, quiz pass, independent Darycheh evaluation), registers
// one handler per verified event type and promotes only through the medal
// assignment service.
require_once __DIR__.'/medal_engine.php';
medal_register_handlers();
// NEXA is the fourth economy on its own: an append-only ledger with a derived
// balance. No rule and no HTTP write route is active for it.
require_once __DIR__.'/nexa.php';
// The pre-approval medal evaluation proposal is kept only as a historical
// read-only simulator (REQUIRES PRODUCT APPROVAL); it is superseded by the
// policy-driven engine in medal_engine.php and is never called by the event
// engine.
require_once __DIR__.'/medal_evaluation.php';
// The approved identity catalog and its idempotent seed. Loading it has no
// side effect; seeding runs only from tools/gamification_catalog.php.
require_once __DIR__.'/gamification_catalog.php';
require_once __DIR__.'/notifications.php';
require_once __DIR__.'/gamification_views.php';
require_once __DIR__.'/nexa_views.php';
require_once __DIR__.'/subscription_views.php';
require_once __DIR__.'/courses_views.php';
require_once __DIR__.'/courses_catalog_views.php';
require_once __DIR__.'/course_page_views.php';
require_once __DIR__.'/messaging.php';
require_once __DIR__.'/support.php';
require_once __DIR__.'/support_api.php';
require_once __DIR__.'/community_shared.php';
require_once __DIR__.'/community_rules.php';
require_once __DIR__.'/community_moderation.php';
require_once __DIR__.'/community_feed.php';
require_once __DIR__.'/community_post.php';
require_once __DIR__.'/community_compose.php';
require_once __DIR__.'/community_compose_views.php';
require_once __DIR__.'/community_panel_views.php';
require_once __DIR__.'/community_follow.php';
require_once __DIR__.'/community_profile.php';
require_once __DIR__.'/profile_views.php';
require_once __DIR__.'/message_views.php';
require_once __DIR__.'/glossary.php';
require_once __DIR__.'/glossary_admin.php';
// Admin panel identity and session. Separate from auth.php on purpose: the
// owner account, its cookie and its CSRF token have nothing to do with the
// student session, and the student login must keep working untouched.
require_once __DIR__.'/admin_auth.php';
require_once __DIR__.'/admin_views.php';
// Task 02: the panel's registry, data services, component kit, shell and pages.
require_once __DIR__.'/admin_routes.php';
require_once __DIR__.'/admin_data.php';
require_once __DIR__.'/admin_ui.php';
require_once __DIR__.'/admin_layout.php';
require_once __DIR__.'/admin_pages.php';
// Task 03: the analytics services, pages and JSON endpoints.
require_once __DIR__.'/analytics.php';
require_once __DIR__.'/admin_analytics_pages.php';
// Task 04: the users module's services and pages.
require_once __DIR__.'/admin_users.php';
require_once __DIR__.'/admin_users_pages.php';
// Task 05: the finance module's services and pages.
require_once __DIR__.'/admin_finance.php';
require_once __DIR__.'/admin_finance_pages.php';
// Task 06: the support queue over the product's existing ticket service.
require_once __DIR__.'/admin_support.php';
require_once __DIR__.'/admin_support_pages.php';
// The owner's read-only view of direct messages, and the help center.
require_once __DIR__.'/admin_messages.php';
require_once __DIR__.'/admin_messages_pages.php';
require_once __DIR__.'/admin_help_pages.php';
// The community administration module: the panel's own view of the forum, over
// the same post and comment tables and the same validation the site uses.
require_once __DIR__.'/admin_community.php';
require_once __DIR__.'/admin_community_pages.php';
// Task 07: the supervision module's read model, pages and writes.
require_once __DIR__.'/admin_moderation.php';
require_once __DIR__.'/admin_moderation_pages.php';
// CSV downloads for every list in the panel, over the same filter builders.
require_once __DIR__.'/admin_export.php';
function h(mixed $value): string { return htmlspecialchars((string)$value, ENT_QUOTES|ENT_SUBSTITUTE, 'UTF-8'); }
// Array form is required: three-argument strtr() maps bytes, which corrupts multibyte Persian digits.
// The digit map itself lives in data.php (plan_number), so the plan figures and
// the rest of the interface always format numbers the same way.
function fa(int|string $v): string { return plan_number((string)$v); }
function latin_digits(string $v): string { return strtr($v,['۰'=>'0','۱'=>'1','۲'=>'2','۳'=>'3','۴'=>'4','۵'=>'5','۶'=>'6','۷'=>'7','۸'=>'8','۹'=>'9','٠'=>'0','١'=>'1','٢'=>'2','٣'=>'3','٤'=>'4','٥'=>'5','٦'=>'6','٧'=>'7','٨'=>'8','٩'=>'9']); }
// Request categories offered on the contact form. The same list is validated
// server-side, so the select cannot be widened by editing the posted HTML.
const CONTACT_CATEGORIES = ['مشکلات فنی','مشکلات حساب کاربری','سؤالات آموزشی','سؤالات مربوط به دوره‌ها','پیشنهاد و انتقاد','همکاری و مشارکت','سایر موارد'];
// Accepts Persian or Latin digits plus separators, and returns an 11-digit
// national mobile number, or an empty string when it cannot be one.
function contact_normalize_phone(string $raw): string {
    $digits=preg_replace('/\D+/u','',latin_digits($raw)) ?? '';
    if (str_starts_with($digits,'98') && strlen($digits)===12) $digits='0'.substr($digits,2);
    if (strlen($digits)===10 && str_starts_with($digits,'9')) $digits='0'.$digits;
    return strlen($digits)===11 && str_starts_with($digits,'09') ? $digits : '';
}
function published_courses(): array { return q("SELECT slug,title,description FROM courses WHERE status='published' ORDER BY id ASC")->fetchAll(); }
// Published curriculum: hash, title, minutes, short summary, lesson text.
// The summary is plain text (no \n); the lesson text may use \n for paragraphs.
const AI_FOUNDATIONS_LESSONS = [
    ['ereh151','مفاهیم پایه و مبانی هوش مصنوعی',52,'آشنایی با مفهوم هوش مصنوعی، تفاوت آن با برنامه‌نویسی معمولی، یادگیری ماشین و نمونه‌های واقعی از زندگی روزمره.','هوش مصنوعی شاخه‌ای از علوم رایانه است که به ساختن سامانه‌هایی می‌پردازد که کاری انجام می‌دهند که تا پیش از این به هوش انسان نیاز داشت: تشخیص چهره در عکس، ترجمهٔ متن، پیشنهاد فیلم و پاسخ دادن به پرسش‌ها.\nتفاوت اصلی هوش مصنوعی با برنامهٔ معمولی در این است که برنامهٔ معمولی قاعده‌ها را از پیش می‌داند، اما یک مدل هوش مصنوعی این قاعده‌ها را از تعداد زیادی نمونه یاد می‌گیرد.\nدر این جلسه مفهوم داده، ویژگی و برچسب، یادگیری نظارت‌شده و بدون نظارت و مسیر کلی دوره را مرور می‌کنیم: ابتدا مفهوم‌ها، بعد داده، سپس اولین مدل، و در پایان نمونه‌ای از کاربردهای واقعی.'],
    ['jlckro2','آشنایی با زبان برنامه‌نویسی پایتون و نحوهٔ نصب پایتون',20,'نصب پایتون، آشنایی با محیط اجرا، pip و کتابخانه‌های پایه‌ای که در ادامهٔ دوره به آن‌ها نیاز داریم.','پایتون یک زبان برنامه‌نویسی سطح بالا و خوانا است که به‌خاطر کتابخانه‌های قدرتمندش، زبان اصلی کار با هوش مصنوعی و تحلیل داده شده است.\nدر این جلسه پایتون را از سایت رسمی نصب می‌کنیم، گزینهٔ Add Python to PATH را فعال می‌کنیم و با pip بسته‌ها را نصب می‌کنیم. محیط مجازی (venv) را می‌سازیم تا بسته‌های هر پروژه جدا بمانند.\nدر پایان یک اسکریپت ساده می‌نویسیم و کتابخانه‌های پایه مانند NumPy، pandas و matplotlib را نصب و آزمایش می‌کنیم.'],
    ['ooz6d75','اولین پروژهٔ عملی و پروژهٔ تشخیص چهره',60,'کار با OpenCV: خواندن و نمایش تصویر، تبدیل رنگ، تغییر اندازه، آستانه‌گذاری و تشخیص چهره با Haar Cascade.','در این جلسه اولین پروژهٔ عملی را با کتابخانهٔ OpenCV می‌سازیم. تصویر را با cv2.imread می‌خوانیم، با cv2.imshow نمایش می‌دهیم و ابعاد آن را با img.shape بررسی می‌کنیم.\nترتیب رنگ OpenCV به‌صورت BGR است؛ با cv2.cvtColor آن را به RGB تبدیل می‌کنیم تا با matplotlib درست نمایش داده شود. سپس تصویر را برش می‌دهیم، با cv2.resize تغییر اندازه می‌دهیم و با cv2.cvtColor به خاکستری تبدیل می‌کنیم.\nبا cv2.threshold تصویر را دودویی می‌کنیم و در نهایت با CascadeClassifier و فایل haarcascade_frontalface_default.xml چهره‌ها را با detectMultiScale پیدا می‌کنیم و با cv2.rectangle دور آن‌ها کادر می‌کشیم.'],
    ['bakrn6p','پروژهٔ رگرسیون و پیش‌بینی دی‌اکسید کربن تولیدشده توسط یک ماشین',63,'رگرسیون، تحلیل داده، هیستوگرام، همبستگی و مقایسهٔ مدل‌های LinearRegression، KNN، درخت تصمیم و XGBoost برای پیش‌بینی CO2.','رگرسیون برای پیش‌بینی یک مقدار پیوستهٔ عددی به کار می‌رود. در این پروژه مقدار دی‌اکسید کربن تولیدشده توسط خودرو را از روی ویژگی‌هایی مانند حجم موتور، تعداد سیلندر و مصرف سوخت پیش‌بینی می‌کنیم.\nداده را با pandas می‌خوانیم و با info، describe و isnull بررسی می‌کنیم. توزیع متغیر هدف را با هیستوگرام (histplot) و همبستگی متغیرها را با heatmap و scatter_matrix می‌بینیم.\nداده را با train_test_split به آموزش و آزمون تقسیم می‌کنیم و چند مدل را مقایسه می‌کنیم: LinearRegression، DecisionTreeRegressor، RandomForestRegressor، KNeighborsRegressor، XGBoost و GradientBoostingRegressor. عملکرد هر مدل را با MAE، RMSE و R2 می‌سنجیم و در پایان CO2 یک خودروی جدید را پیش‌بینی می‌کنیم.'],
    ['atrkj08','پروژهٔ Classification و پروژهٔ تشخیص دیابت',58,'دسته‌بندی، مقیاس‌بندی داده، LabelEncoder و مقایسهٔ مدل‌های LogisticRegression، KNN، RandomForest، Naive Bayes و SVM برای تشخیص دیابت.','دسته‌بندی (classification) برای پیش‌بینی یک برچسب یا کلاس به کار می‌رود. در این پروژه ابتلا یا عدم ابتلا به دیابت را از روی ویژگی‌هایی مانند قند خون، فشار خون و سن پیش‌بینی می‌کنیم.\nداده را با pandas می‌خوانیم، مقادیر متنی را با LabelEncoder به عدد تبدیل می‌کنیم و مقادیر گمشده را با میانگین ستون پر می‌کنیم. توزیع کلاس‌ها را با countplot و توزیع قند خون را با هیستوگرام می‌بینیم و همبستگی را با heatmap بررسی می‌کنیم.\nداده را با train_test_split تقسیم و با MinMaxScaler مقیاس‌بندی می‌کنیم. سپس چند مدل را مقایسه می‌کنیم: LogisticRegression، KNeighborsClassifier، RandomForestClassifier، DecisionTreeClassifier، XGBoost، GradientBoostingClassifier، GaussianNB و SVM. دقت هر مدل را با accuracy_score می‌سنجیم و وضعیت یک بیمار جدید را پیش‌بینی می‌کنیم.'],
    ['frzh61x','پروژهٔ عملی یادگیری بدون نظارت و پروژهٔ خوشه‌بندی ارقام دست‌نویس',51,'خوشه‌بندی با KMeans، کاهش ابعاد با PCA، روش Elbow، Silhouette و ارزیابی خوشه‌ها با NMI و ARI روی مجموعهٔ ارقام دست‌نویس.','یادگیری بدون نظارت یعنی داده‌ها برچسب ندارند و مدل خودش الگو و گروه پیدا می‌کند. در این پروژه ارقام دست‌نویس را با KMeans خوشه‌بندی می‌کنیم.\nمجموعه‌دادهٔ load_digits شامل تصاویر ۸×۸ است. داده را با StandardScaler مقیاس‌بندی می‌کنیم و با PCA ابعاد را کاهش می‌دهیم؛ پارامتر n_components=0.90 مؤلفه‌هایی را نگه می‌دارد که ۹۰٪ واریانس را توضیح می‌دهند و نمودار مجموع تجمعی واریانس (np.cumsum) این انتخاب را نشان می‌دهد.\nتعداد مناسب خوشه را با روش Elbow (نمودار inertia) و Silhouette بررسی می‌کنیم. سپس KMeans را با ۱۰ خوشه اجرا می‌کنیم و کیفیت خوشه‌بندی را با silhouette_score، NMI و ARI می‌سنجیم. در پایان با PCA دوبعدی خوشه‌ها را روی نمودار می‌بینیم و مراکز خوشه را با inverse_transform به تصویر ۸×۸ برمی‌گردانیم.'],
    ['onq7d3r','آشنایی با یادگیری عمیق و پروژهٔ شبکهٔ عصبی',48,'آشنایی با شبکهٔ عصبی و مفاهیم یادگیری عمیق؛ ساختار نورون، لایه‌ها، وزن و بایاس، epoch و چرخهٔ یادگیری، و ساخت دو مدل واقعی با Keras برای پیش‌بینی CO2 و تشخیص دیابت.','یادگیری عمیق شاخه‌ای از یادگیری ماشین است که مدل را از تعداد زیادی لایهٔ ساده می‌سازد تا خودش ویژگی‌ها را از داده یاد بگیرد؛ همان چیزی که در پروژه‌های قبلی دستی با مهندسی ویژگی انجام می‌دادیم.\\n## نورون، وزن و بایاس\\nهر نورون یک محاسبهٔ کوچک است: هر ورودی را در یک عدد ضرب می‌کند، حاصل‌ها را جمع می‌کند و یک عدد ثابت به آن اضافه می‌کند، سپس نتیجه را از یک تابع فعال‌سازی می‌گذراند.\\n**وزن (Weight)** میزان تأثیر هر ورودی روی محاسبات نورون را مشخص می‌کند. وزن بزرگ یعنی آن ورودی در تصمیم نورون سهم بیشتری دارد و وزن نزدیک به صفر یعنی تقریباً بی‌اثر است.\\n**بایاس (Bias)** یک مقدار قابل یادگیری است که به محاسبات نورون اضافه می‌شود تا شبکه در یادگیری الگوهای موجود در داده انعطاف بیشتری داشته باشد. بدون بایاس، هر نورون مجبور است از مبدأ مختصات بگذرد و بسیاری از الگوها را نمی‌تواند جا بیندازد.\\nوزن و بایاس هر دو «پارامتر» هستند: همان عددهایی که آموزش، مقدارشان را تغییر می‌دهد.\\n## لایه‌ها\\nشبکهٔ عصبی از چند لایه تشکیل شده است: لایهٔ ورودی که ویژگی‌ها را می‌گیرد، یک یا چند لایهٔ پنهان که محاسبه و تبدیل انجام می‌دهند، و لایهٔ خروجی که پاسخ نهایی را می‌دهد. در پروژهٔ امروز، مدل رگرسیون یک لایهٔ پنهان با ۳۰ نورون دارد و مدل دسته‌بندی دو لایهٔ پنهان با ۸ و ۱۶ نورون.\\nهر اتصال در لایهٔ `Dense` یک وزن دارد؛ به همین دلیل تعداد پارامترها با تعداد نورون‌ها و ورودی‌ها بالا می‌رود. تابع `model.summary()` همین پارامترها را نشان می‌دهد.\\n## epoch یعنی چه\\n**epoch** یعنی اینکه شبکهٔ عصبی یک بار کامل همهٔ نمونه‌های مجموعهٔ داده را پردازش کند. اگر ۱۰۰۰ نمونه داشته باشی و `epochs=100` بگذاری، مدل ۱۰۰ بار روی همان ۱۰۰۰ نمونه می‌گردد و هر دور وزن‌ها را کمی اصلاح می‌کند.\\nepoch زیاد لزوماً بهتر نیست: بعد از چند دور، خطای آموزش پایین می‌آید اما مدل ممکن است روی دادهٔ آموزش «حفظ» کند و روی دادهٔ ندیده ضعیف شود (بیش‌برازش).\\n## چرخهٔ یادگیری و ترتیب مراحل\\nدر هر دور آموزش، چهار مرحله به ترتیب اجرا می‌شوند:\\n۱. **Forward Propagation (انتشار رو به جلو):** اولین مرحله است. داده از لایهٔ ورودی وارد می‌شود، از لایه‌های پنهان می‌گذرد و به خروجی می‌رسد. یعنی مدل با وزن‌ها و بایاس‌های فعلی یک پیش‌بینی می‌سازد.\\n۲. **Loss Calculation (محاسبهٔ خطا):** پیش‌بینی با مقدار واقعی مقایسه می‌شود و فاصلهٔ آن‌ها به یک عدد تبدیل می‌شود.\\n۳. **Back Propagation (انتشار رو به عقب):** خطا از خروجی به عقب برمی‌گردد و سهم هر وزن و بایاس در آن خطا مشخص می‌شود (گرادیان).\\n۴. **Weight Update (به‌روزرسانی وزن‌ها):** وزن‌ها و بایاس‌ها در جهتی که خطا را کم می‌کند کمی تغییر می‌کنند.\\n## Loss چیست\\n**Loss** به مقدار خطای پیش‌بینی نسبت به مقدار واقعی گفته می‌شود. عددی که نشان می‌دهد مدل چقدر از جواب درست فاصله دارد؛ هر چه کمتر، بهتر.\\nبرای مسئلهٔ رگرسیون (مثل پیش‌بینی CO2 که یک عدد پیوسته است) از `mean_squared_error` استفاده می‌کنیم. برای دسته‌بندی دوکلاسه (دیابت: بیمار یا سالم) از `binary_crossentropy` استفاده می‌کنیم، چون خروجی یک احتمال بین صفر و یک است.\\n## Optimizer چیست\\n**Optimizer (بهینه‌ساز)** مسئول به‌روزرسانی وزن‌ها و بایاس‌های شبکه است. او گرادیانی را که مرحلهٔ انتشار رو به عقب داده می‌گیرد و تصمیم می‌گیرد هر پارامتر با چه سرعتی و در چه جهتی تغییر کند.\\nدر این پروژه از `adam` استفاده می‌کنیم؛ بهینه‌سازی که نرخ یادگیری را برای هر پارامتر جداگانه تنظیم می‌کند و در عمل برای شروع، انتخاب مطمئنی است.\\n## پروژهٔ عملی: دو مدل با Keras\\nنوت‌بوک این جلسه دو مسئله را کنار هم حل می‌کند. داده را با pandas می‌خوانیم (`co2.csv` و `diabetes.csv`)، ویژگی‌ها را با `drop` جدا می‌کنیم و مقدار هدف را برای دیابت با `map({"N":0,"Y":1})` به صفر و یک تبدیل می‌کنیم، چون مدل عدد می‌فهمد نه حرف.\\nداده را با `train_test_split(..., test_size=0.2, random_state=42)` به آموزش و اعتبارسنجی تقسیم می‌کنیم. برای مدل دسته‌بندی، مقیاس‌بندی مهم است: `StandardScaler` را فقط روی دادهٔ آموزش `fit` می‌کنیم و روی دادهٔ اعتبارسنجی `transform`، تا اطلاعات دادهٔ آزمون به آموزش نشت نکند.\\nمدل رگرسیون: لایهٔ ورودی با ۵ ویژگی، یک `Dense(30, activation=\'relu\')`، و خروجی `Dense(1)` بدون تابع فعال‌سازی چون مقدار عددی می‌خواهیم.\\nمدل دسته‌بندی: ورودی با ۸ ویژگی، لایه‌های پنهان `Dense(8, activation=\'relu\')` و `Dense(16, activation=\'relu\')`، و خروجی `Dense(1, activation=\'sigmoid\')` که احتمال را بین صفر و یک نگه می‌دارد.\\nبعد `compile` با loss و optimizer مناسب، و `fit(..., epochs=100)`. خروجی `fit` یک تاریخچه دارد: `train_model.history[\'loss\']` خطای هر دور را نگه می‌دارد و نمودار آن را با matplotlib می‌بینیم. شیب این نمودار می‌گوید آموزش خوب پیش رفته یا نه.\\nدر پایان پیش‌بینی می‌کنیم: یک خودروی تازه با پنج ویژگی وارد مدل رگرسیون می‌شود و CO2 آن را می‌گیریم؛ یک فرد تازه با هشت ویژگی وارد مدل دسته‌بندی می‌شود و احتمال بیمار بودنش را می‌بینیم.\\n## نکتهٔ ارزیابی\\nخطای آموزش پایین به‌تنهایی دلیل خوب بودن مدل نیست. همیشه خطای آموزش و خطای اعتبارسنجی را کنار هم ببین؛ اگر یکی پایین بیاید و دیگری بالا برود، مدل در حال حفظ کردن داده است، نه یاد گرفتن الگو.'],
    ['olh4u8x','اصطلاحات پیشرفتهٔ دنیای هوش مصنوعی',34,'ده مفهوم پیشرفتهٔ دنیای هوش مصنوعی با تعریف، مثال و تفاوت‌هایشان: هوش مصنوعی مولد، مدل زبانی بزرگ، توکن‌سازی، چندوجهی، یادگیری انتقالی، تنظیم دقیق، استنتاج، RAG، عامل هوش مصنوعی و هوش مصنوعی توضیح‌پذیر.','این جلسه واژه‌نامهٔ عملی دنیای امروز هوش مصنوعی است: ده اصطلاحی که در خبرها، ابزارها و گفت‌وگوهای کاری می‌شنوی. هدف، حفظ کردن تعریف نیست؛ این است که بدانی هر مفهوم چه کاری می‌کند و با کدام مفهوم دیگر اشتباه گرفته می‌شود.\\n## ۱. Generative AI — هوش مصنوعی مولد\\nدسته‌ای از سیستم‌ها که بر اساس الگوهای یادگرفته از داده‌های آموزشی، محتوای جدید تولید می‌کنند: متن، تصویر، صدا، موسیقی، ویدئو و کد.\\nتفاوتش با مدل‌هایی که قبلاً ساختیم: در Classification هدف دسته‌بندی است (اسپم یا نه)، در Regression هدف پیش‌بینی یک عدد است (قیمت خانه)، اما در Generative AI هدف تولید محتوای تازه است.\\nنکتهٔ مهم: خروجی مولد همیشه درست نیست و می‌تواند اطلاعات اشتباه اما روان تولید کند.\\n## ۲. LLM — مدل زبانی بزرگ\\nمدلی که برای پردازش و تولید زبان انسانی با حجم بسیار زیادی متن آموزش دیده است. «بزرگ» یعنی دادهٔ زیاد و پارامتر زیاد. پارامتر همان مقدار قابل یادگیری است که مدل در طول آموزش تنظیم می‌کند.\\nبسیاری از LLMهای مولد، توکن بعدی را بر اساس توکن‌های قبلی پیش‌بینی می‌کنند و همین کار را ادامه می‌دهند تا پاسخ کامل شود.\\nLLM همان Generative AI نیست: Generative AI گسترده‌تر است و تصویر و صدا را هم شامل می‌شود؛ LLM زیرمجموعهٔ آن است.\\n## ۳. Tokenization — توکن‌سازی\\nتقسیم متن به بخش‌های کوچک‌تر (توکن) پیش از پردازش. توکن همیشه برابر یک کلمهٔ کامل نیست؛ می‌تواند بخشی از کلمه یا یک علامت نگارشی باشد. سپس هر توکن به یک شناسهٔ عددی تبدیل می‌شود، چون مدل با عدد کار می‌کند نه با متن خام.\\nتعداد توکن روی هزینه و منابع اثر دارد، و هر مدل سقفی برای توکن‌های ورودی دارد که به آن Context Window می‌گویند.\\n## ۴. Multimodal AI — هوش مصنوعی چندوجهی\\nسیستمی که می‌تواند چند نوع داده را دریافت، پردازش یا تولید کند: متن، تصویر، صدا و ویدئو. مثلاً عکس یک خودرو را می‌دهیم و می‌پرسیم چه رنگی است.\\nتفاوتش با LLM: LLM به نوع مدل اشاره دارد، Multimodal به قابلیت کار با چند نوع داده. یک LLM می‌تواند فقط متنی باشد، و یک مدل چندوجهی می‌تواند بر پایهٔ یک LLM ساخته شود.\\n## ۵. Transfer Learning — یادگیری انتقالی\\nاستفاده از دانش و الگوهایی که یک مدل در مسئلهٔ قبلی یاد گرفته، برای مسئلهٔ جدید. مثلاً مدلی که با میلیون‌ها تصویر آموزش دیده لبه و بافت و شکل را می‌شناسد؛ همان دانش را برای تشخیص گربه و سگ به کار می‌بریم.\\nفایده‌اش کاهش زمان آموزش و نیاز به دادهٔ کمتر است. Hugging Face یک پلتفرم برای دسترسی به مدل‌های از پیش آموزش‌دیده است، نه خودِ روش یادگیری انتقالی؛ و صرف دانلود یک مدل، Transfer Learning نیست.\\n## ۶. Fine-tuning — تنظیم دقیق\\nآموزش مجدد یک مدل از پیش آموزش‌دیده با داده‌های جدید و مخصوص یک وظیفه، تا برای همان وظیفه بهتر شود. در این فرایند پارامترهای مدل تغییر می‌کنند.\\nتفاوتش با Transfer Learning: یادگیری انتقالی رویکرد کلی است، Fine-tuning یکی از روش‌های رایج اجرای آن.\\n## ۷. Inference — استنتاج\\nاستفاده از مدل آموزش‌دیده برای پردازش دادهٔ جدید و تولید خروجی. در Training مدل یاد می‌گیرد و پارامترها تنظیم می‌شوند؛ در Inference فقط از دانش موجود استفاده می‌شود.\\nInference مخصوص شبکهٔ عصبی نیست؛ رگرسیون و دسته‌بندی ساده هم مرحلهٔ استنتاج دارند.\\n## ۸. RAG — تولید تقویت‌شده با بازیابی\\nرویکردی که به مدل زبانی کمک می‌کند هنگام پاسخ‌گویی، علاوه بر دانش خودش، از منابع خارجی هم استفاده کند: سؤال می‌آید، اطلاعات مرتبط از اسناد جست‌وجو و بازیابی می‌شود، همراه سؤال به مدل داده می‌شود و مدل پاسخ را با آن اطلاعات می‌سازد.\\nدر بسیاری از پیاده‌سازی‌ها بازیابی با Embedding و پایگاه دادهٔ برداری انجام می‌شود. نکتهٔ کلیدی: RAG پارامترهای مدل را آموزش مجدد نمی‌دهد؛ RAG اطلاعات را هنگام پاسخ می‌دهد، Fine-tuning پارامترها را عوض می‌کند.\\n## ۹. AI Agent — عامل هوش مصنوعی\\nسیستمی که برای رسیدن به یک هدف، اطلاعات را بررسی می‌کند، تصمیم می‌گیرد، مراحل را برنامه‌ریزی می‌کند و با ابزارها اقدام می‌کند. مثلاً می‌گوییم بررسی کن کدام مشتری فاکتور پرداخت‌نشده دارد و گزارش بده؛ Agent به پایگاه داده وصل می‌شود، فاکتورها را می‌خواند و گزارش می‌سازد.\\nهر چت‌باتی Agent نیست: چت‌بات پاسخ می‌دهد، Agent کار انجام می‌دهد. میزان استقلال Agent به طراحی و سطح دسترسی‌اش بستگی دارد و برای عملیات حساس باید محدودیت و تأیید انسانی داشته باشد.\\n## ۱۰. Explainable AI — هوش مصنوعی توضیح‌پذیر\\nروش‌هایی که تلاش می‌کنند سهم ویژگی‌های مختلف در تصمیم مدل را برای انسان قابل‌فهم کنند. مثلاً مدل می‌گوید یک بیمار در گروه پرخطر است؛ پزشک می‌خواهد بداند نقش سن بیشتر بوده یا فشار خون.\\nدر پزشکی، مالی و تصمیم‌های حساس، فقط داشتن پیش‌بینی کافی نیست. البته توضیح XAI همیشه به معنی کشف دقیق فرایند داخلی مدل نیست؛ معمولاً تحلیلی از رفتار مدل و تأثیر ویژگی‌هاست.\\n## جمع‌بندی\\nاین ده مفهوم یک زنجیره می‌سازند: داده و متن آماده می‌شود (Tokenization)، مدل ساخته و آموزش داده می‌شود (Training، Fine-tuning، Transfer Learning)، پاسخ می‌دهد (Inference)، می‌تواند به منابع بیرونی وصل شود (RAG)، می‌تواند کار انجام دهد (Agent)، و در نهایت باید بتوانیم تصمیمش را توضیح دهیم (XAI).'],
];

// Per-course presentation the schema does not carry: the cover artwork, the
// instructor, and the honest prose a page can only say about one course. The
// course table has no level, topic, prerequisite or instructor column, so this
// registry is the smallest place to state those facts instead of inventing a
// column the product never asked for. A course with no entry simply renders
// without those sections.
const COURSE_PROFILES = [
    'ai-foundations'=>[
        'cover'=>['src'=>'assets/images/courses/intro-to-ai/intro-to-ai-course-cover.webp','width'=>898,'height'=>1122,'alt'=>'کاور دورهٔ ورود به دنیای هوش مصنوعی از صفر'],
        // The shelf card's one line. It sells the outcome rather than counting
        // lessons, so the card stays about what the course gives you.
        'card_blurb'=>'از اولین مفهوم تا اولین پروژه: یاد بگیر داده را بفهمی، مدل بسازی و نتیجه را با معیار واقعی بسنجی.',
        'level'=>'مقدماتی',
        'language'=>'فارسی',
        'format'=>'ویدیو + متن درس + آزمون',
        'instructor'=>[
            'name'=>'مهدی نخعی',
            'role'=>'مدرس دوره',
            'photo'=>'assets/images/instructors/instructor-mahdi-nakhaie.webp',
            'width'=>1086,
            'height'=>1448,
            'intro'=>'دوره‌های Noventix را از دل کار واقعی می‌سازم: هر جلسه یک قدم مشخص است که در پایانش چیزی قابل اجرا در دست داری.',
            // The accounts the Noventix footer already links to, kept in one
            // place so the profile card and the footer cannot disagree.
            'social'=>[
                ['label'=>'Instagram','handle'=>'noventix.ir','href'=>'https://instagram.com/noventix.ir','icon'=>'instagram'],
                ['label'=>'Telegram','handle'=>'noventix_ir','href'=>'https://t.me/noventix_ir','icon'=>'telegram'],
                ['label'=>'Bale','handle'=>'noventix_ir','href'=>'https://ble.ir/noventix_ir','icon'=>'bale'],
            ],
        ],
        // The long introduction. Only this course file states it; a course
        // without the key shows the short description alone.
        'intro_long'=>[
            'این دوره از نقطه‌ای شروع می‌شود که بیشتر آموزش‌ها از آن رد می‌شوند: تفاوت یک برنامهٔ معمولی با سامانه‌ای که از داده یاد می‌گیرد. جلسهٔ اول همین تفاوت را با مثال‌های روزمره روشن می‌کند تا بقیهٔ مسیر روی یک پایهٔ درست بنا شود.',
            'بعد از مفهوم، نوبت ابزار است. پایتون نصب و آماده می‌شود، محیط مجازی ساخته می‌شود و کتابخانه‌های پایه آزمایش می‌شوند؛ چون بدون یک محیط سالم، هیچ پروژه‌ای جلو نمی‌رود.',
            'از جلسهٔ سوم به بعد هر جلسه یک پروژهٔ کامل است: تشخیص چهره با OpenCV، پیش‌بینی دی‌اکسید کربن با رگرسیون، تشخیص دیابت با دسته‌بندی و خوشه‌بندی ارقام دست‌نویس با یادگیری بدون نظارت. در هر پروژه داده خوانده می‌شود، چند مدل مقایسه می‌شوند و نتیجه با معیار مشخص سنجیده می‌شود.',
            'هدف این نیست که فقط اسم کتابخانه‌ها را بشناسی؛ هدف این است که در پایان هر جلسه بتوانی همان کار را خودت انجام دهی و بدانی چرا آن مدل را انتخاب کرده‌ای.',
        ],
        'audience'=>[
            'کسانی که تازه می‌خواهند بدانند هوش مصنوعی در عمل چگونه ساخته می‌شود.',
            'دانشجو یا کارشناس غیرفنی که می‌خواهد اولین پروژه‌ها را خودش اجرا کند.',
            'کسی که چند ویدیو پراکنده دیده و حالا مسیر منظم می‌خواهد.',
        ],
        'prerequisites_text'=>'این دوره به پیش‌نیاز خاصی نیاز ندارد و برای شروع، آشنایی قبلی با هوش مصنوعی ضروری نیست.',        // The four benefit cards. Each names what this curriculum actually
        // covers, and the icon key is drawn by the template, not chosen per card
        // at random.
        'benefits'=>[
            ['icon'=>'context','title'=>'کار با Concept و داده','text'=>'یاد می‌گیری داده‌ای که یک پروژه لازم دارد را بشناسی، بخوانی و برای مدل آماده کنی؛ از پاک‌سازی مقادیر گمشده تا مقیاس‌بندی ویژگی‌ها.'],
            ['icon'=>'agents','title'=>'کار با کتابخانه‌های یادگیری ماشین','text'=>'با scikit-learn، pandas و NumPy کار می‌کنی و می‌بینی هر مدل در چه مرحله‌ای از یک پروژه به کار می‌آید.'],
            ['icon'=>'build','title'=>'توسعهٔ پروژهٔ واقعی','text'=>'یاد می‌گیری چطور از مرحلهٔ خواندن داده تا ارزیابی نتیجه، یک پروژهٔ کامل را مرحله‌به‌مرحله جلو ببری و انتخاب‌هایت را توضیح دهی.'],
            ['icon'=>'features','title'=>'پیاده‌سازی قابلیت‌های کاربردی','text'=>'با ساخت قابلیت‌هایی مثل تشخیص چهره، پیش‌بینی مقدار و دسته‌بندی، همان کارهایی را انجام می‌دهی که در پروژه‌های واقعی لازم می‌شود.'],
        ],
        // Practical projects this course actually walks through, drawn from its
        // own lesson list. No demo is claimed that the repository does not have.
        'projects'=>[
            'تشخیص چهره در تصویر با OpenCV و Haar Cascade',
            'پیش‌بینی دی‌اکسید کربن خودرو با رگرسیون و مقایسهٔ چند مدل',
            'تشخیص دیابت با دسته‌بندی و مقیاس‌بندی داده',
            'خوشه‌بندی ارقام دست‌نویس با KMeans و کاهش ابعاد با PCA',
            'ارزیابی مدل‌ها با MAE، RMSE، R2، accuracy، Silhouette، NMI و ARI',
        ],
        // The prerequisite and tools prose, kept verbatim per course because the
        // wording is a product decision, not a derived field. The prerequisite
        // sentence is the whole answer this course gives; it is shown on its own
        // line, without badges or a second paragraph.
        'prerequisites_text'=>'این دوره به پیش‌نیاز خاصی نیاز ندارد و برای شروع، آشنایی قبلی با هوش مصنوعی ضروری نیست.',
        'tools_text'=>'برای شروع به یک کامپیوتر و اینترنت نیاز داری. در طول دوره ابزارهای موردنیاز، روش نصب و نحوهٔ استفاده از آن‌ها معرفی می‌شوند.',
        'tools_note'=>'بعضی ابزارها گزینه‌های رایگان دارند و برای استفاده از برخی قابلیت‌ها یا سرویس‌ها ممکن است به اشتراک نیاز داشته باشی.',
        // Questions a course page answers for its own subject. They are kept
        // per course: the answers name the tools and projects this curriculum
        // actually covers, so a page can never borrow another course's claims.
        'faq'=>[
            ['این دوره چه چیزی به من می‌دهد؟','از مفهوم هوش مصنوعی و تفاوتش با برنامهٔ معمولی شروع می‌کنیم، پایتون را برای کار با داده آماده می‌کنیم و بعد چهار پروژهٔ کامل می‌سازیم: تشخیص چهره، پیش‌بینی دی‌اکسید کربن، تشخیص دیابت و خوشه‌بندی ارقام دست‌نویس.'],
            ['آیا دوره پروژه‌محور است؟','بله. از جلسهٔ سوم به بعد هر جلسه یک پروژهٔ واقعی است: داده خوانده و پاک‌سازی می‌شود، چند مدل با هم مقایسه می‌شوند و نتیجه با معیار مشخص (مثل MAE، RMSE، R2 یا accuracy) سنجیده می‌شود.'],
            ['پیش‌نیاز دوره چیست؟','آشنایی مقدماتی با رایانه و کار با فایل‌ها کافی است. نیازی به دانش قبلی دربارهٔ هوش مصنوعی نداری؛ مفاهیم از پایه بررسی می‌شوند. جلسه‌ها را به ترتیب دنبال کن، چون هر جلسه بر جلسهٔ قبل بنا می‌شود.'],
            ['به چه ابزارهایی نیاز دارم؟','یک رایانه و اینترنت. پایتون ۳ و کتابخانه‌های NumPy، pandas، matplotlib و OpenCV را در طول دوره نصب و آزمایش می‌کنیم؛ روش نصب و محیط مجازی هم آموزش داده می‌شود.'],
            ['پشتیبانی و به‌روزرسانی دوره چگونه است؟','دوره ضبط‌شده است و در زمان مناسب خودت می‌بینی. اگر در یادگیری به مشکلی برخوردی، از مسیر پشتیبانی سؤالت را مطرح کن.'],
        ],
    ],
];

// The course-level introduction clip. It is not one of the lessons, so it is
// kept here with the cover that replaces the player's own default frame; a
// course without an entry keeps previewing its first lesson that has a video.
const COURSE_INTRO_VIDEOS = [
    'ai-foundations'=>[
        'hash'=>'lhu79lu',
        'poster'=>'assets/images/courses/ai-foundations/intro-to-ai-video-poster.webp',
        'title'=>'دوره را در یک ویدیو ببین',
    ],
];

// Downloadable files per session, served from public/assets/course/.
const AI_FOUNDATIONS_ATTACHMENTS = [
    1=>[],
    2=>[],
    3=>[['haarcascade_frontalface_default.xml','مدل تشخیص چهره (Haar Cascade)'],['session3_b69258c4.ipynb','نوت‌بوک جلسهٔ سوم']],
    4=>[['co2.csv','دادهٔ CO2 خودروها'],['session4_8237cf19.ipynb','نوت‌بوک جلسهٔ چهارم'],['scatter_matrix_2f7ed8c5.jpg','نمودار Scatter Matrix']],
    5=>[['diabetes.csv','دادهٔ دیابت'],['session5_4575eeb5.ipynb','نوت‌بوک جلسهٔ پنجم'],['scatter_matrix_a8f78b22.jpg','نمودار Scatter Matrix']],
    6=>[['session6_cd7aa13b.ipynb','نوت‌بوک جلسهٔ ششم']],
    7=>[['co2.csv','دادهٔ CO2 خودروها (تمرین رگرسیون)'],['diabetes.csv','دادهٔ دیابت (تمرین دسته‌بندی)'],['session7_c3f7a2e1.ipynb','نوت‌بوک جلسهٔ هفتم: پروژهٔ یادگیری عمیق']],
    8=>[],
];

function seed_ai_foundations(): void {
    $course=q("SELECT id FROM courses WHERE slug=?",['ai-foundations'])->fetchColumn();
    if (!$course) {
        q('INSERT INTO courses(slug,title,description,estimated_duration_minutes,status) VALUES (?,?,?,?,?)',['ai-foundations','ورود به دنیای هوش مصنوعی از صفر','هشت جلسهٔ کوتاه و مرحله‌به‌مرحله برای شناخت هوش مصنوعی: از مفهوم‌های پایه تا داده، اولین پروژه‌ها و پروژهٔ یادگیری عمیق.',390,'published']);
        $course=(int)db()->lastInsertId();
    }
    $course=(int)$course;
    $expected=sum_curriculum_minutes();
    q('UPDATE courses SET title=?,description=?,estimated_duration_minutes=?,status=? WHERE id=?',['ورود به دنیای هوش مصنوعی از صفر','هشت جلسهٔ کوتاه و مرحله‌به‌مرحله برای شناخت هوش مصنوعی: از مفهوم‌های پایه تا داده، اولین پروژه‌ها و پروژهٔ یادگیری عمیق.',$expected,'published',$course]);
    $seen=[];
    foreach (AI_FOUNDATIONS_LESSONS as $index=>[$hash,$title,$minutes,$summary,$text]) {
        $position=$index+1;
        $seen[]=$position;
        // The outline writes paragraph breaks as a literal \n inside a quoted
        // string, which PHP keeps as two characters. They become real newlines
        // here, once, so the lesson page's nl2br splits the text into
        // paragraphs instead of printing a backslash and an n mid-sentence.
        $body=$summary."\n\n".str_replace('\\n',"\n",$text);
        $id=q('SELECT id FROM lessons WHERE course_id=? AND position=?',[$course,$position])->fetchColumn();
        if ($id) q('UPDATE lessons SET title=?,content=?,duration_minutes=?,status=?,video_url=? WHERE id=?',[$title,$body,$minutes,'published',$hash,(int)$id]);
        else q('INSERT INTO lessons(course_id,title,content,position,duration_minutes,status,video_url) VALUES (?,?,?,?,?,?,?)',[$course,$title,$body,$position,$minutes,'published',$hash]);
    }
    // Older seeds published extra lessons; releasing them keeps the outline at
    // the eight sessions the course page promises.
    $stale=q('SELECT id FROM lessons WHERE course_id=? AND status=? AND position NOT IN ('.implode(',',array_map('intval',$seen)).')',[$course,'published'])->fetchAll();
    foreach ($stale as $row) q('UPDATE lessons SET status=? WHERE id=?',['draft',(int)$row['id']]);
    // Each session is graded on its own 20-question set in curriculum/, so
    // editors can revise a quiz without touching PHP.
    $lessonIds=q('SELECT id FROM lessons WHERE course_id=? ORDER BY position ASC',[$course])->fetchAll(PDO::FETCH_COLUMN);
    foreach ($lessonIds as $index=>$lessonId) {
        $file=dirname(__DIR__).'/curriculum/ai-foundations-session'.($index+1).'-quiz.json';
        $quiz=json_decode((string)file_get_contents($file),true,512,JSON_THROW_ON_ERROR);
        if (!is_array($quiz['questions'] ?? null) || !$quiz['questions']) throw new RuntimeException('Quiz content is missing: '.basename($file));
        $json=json_encode($quiz['questions'],JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);
        $pass=(int)$quiz['pass_percent'];
        $sql='INSERT INTO lesson_quizzes(lesson_id,pass_percent,questions_json) VALUES (?,?,?)';
        $sql.=db()->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql' ? ' ON DUPLICATE KEY UPDATE pass_percent=VALUES(pass_percent),questions_json=VALUES(questions_json)' : ' ON CONFLICT(lesson_id) DO UPDATE SET pass_percent=excluded.pass_percent,questions_json=excluded.questions_json';
        q($sql,[(int)$lessonId,$pass,$json]);
    }
}

function sum_curriculum_minutes(): int {
    $total=0;
    foreach (AI_FOUNDATIONS_LESSONS as $lesson) $total+=(int)$lesson[2];
    return $total;
}

function seed_demo_courses(): void {
    seed_ai_foundations();
}
function verified_lesson_completion(?array $progress,?array $quiz): bool {
    return $progress!==null && $quiz!==null && (int)$progress['completed']===1 && $progress['status']==='completed' && !empty($progress['completed_at']) && hash_equals(hash('sha256',json_encode($quiz,JSON_THROW_ON_ERROR)),(string)($progress['quiz_version'] ?? ''));
}
function lesson_learning_status(?array $progress,?array $quiz=null): string {
    if ($progress===null) return 'not_started';
    $position=progress_number($progress['last_position']);
    $watched=progress_number($progress['watched_seconds']);
    $percentage=progress_number($progress['percentage']);
    if ($position===null || $watched===null || $percentage===null || $percentage>100) return 'not_started';
    if (verified_lesson_completion($progress,$quiz)) return 'completed';
    if ((int)$progress['completed']===1) return 'not_started';
    return (int)$progress['completed']===0 && $progress['status']==='started' && $progress['completed_at']===null && ($position>0 || $watched>0 || $percentage>0) ? 'in_progress' : 'not_started';
}
function course_workspace(int $userId,string $slug,?int $requestedLesson=null): ?array {
    $course=q("SELECT c.id,c.slug,c.title,c.description,c.estimated_duration_minutes FROM courses c INNER JOIN enrollments e ON e.course_slug=c.slug AND e.user_id=? WHERE c.slug=? AND c.status='published'",[$userId,$slug])->fetch();
    if (!$course || !user_can_course(['id'=>$userId],$slug)) return null;
    if ($requestedLesson!==null && !q("SELECT id FROM lessons WHERE id=? AND course_id=? AND status='published'",[$requestedLesson,$course['id']])->fetch()) return null;
    $course['lessons']=q("SELECT id,title,content,position,duration_minutes,video_url FROM lessons WHERE course_id=? AND status='published' ORDER BY position ASC",[$course['id']])->fetchAll();
    $progress=[];
    foreach (q("SELECT p.lesson_id,p.watched_seconds,p.last_position,p.percentage,p.completed,p.status,p.completed_at,p.quiz_version,p.quiz_score,p.quiz_answers FROM lesson_progress p INNER JOIN lessons l ON l.id=p.lesson_id WHERE p.user_id=? AND l.course_id=? AND l.status='published'",[$userId,$course['id']])->fetchAll() as $row) $progress[(int)$row['lesson_id']]=$row;
    foreach ($course['lessons'] as &$lesson) $lesson['learning_status']=lesson_learning_status($progress[(int)$lesson['id']] ?? null,lesson_quiz_for_lesson((int)$lesson['id']));
    unset($lesson);
    // A session unlocks only after the previous one is completed (its quiz passed).
    $previousCompleted=true;
    foreach ($course['lessons'] as &$lesson) {
        $lesson['locked']=!$previousCompleted;
        $previousCompleted=$lesson['learning_status']==='completed';
    }
    unset($lesson);
    $selectedId=$requestedLesson ?? (int)($course['lessons'][0]['id'] ?? 0);
    $course['quiz']=$selectedId ? lesson_quiz_for_lesson($selectedId) : null;
    // The quiz payload sent to the browser never carries the correct answers;
    // grading happens in submit_lesson_quiz() on the server.
    if ($course['quiz']) $course['quiz']['questions']=array_map(static fn(array $q): array=>['prompt'=>$q['prompt'],'options'=>$q['options']],$course['quiz']['questions']);
    // The exam is now an attempt with its own state. What the page needs is
    // read here, once, so the view never has to guess where an attempt stands.
    $course['quiz_result']=null;
    $course['exam']=null;
    if ($selectedId && $course['quiz']) {
        // A half-finished attempt is a real state the page has to show: how far
        // into the exam the learner got, so returning to it resumes with that
        // position visible instead of a bare "resume" button.
        $open=exam_open_attempt($userId,$selectedId);
        $progress=null;
        if ($open!==null) {
            $answered=(int)q('SELECT COUNT(*) FROM quiz_attempt_answers WHERE attempt_id=?',[(int)$open['id']])->fetchColumn();
            $progress=[
                'position'=>(int)$open['position'],
                'answered'=>$answered,
                'total'=>(int)$open['question_count'],
            ];
        }
        $course['exam']=[
            'available'=>true,
            'pass_percent'=>EXAM_PASS_PERCENT,
            'attempts'=>exam_attempt_count($userId,$selectedId),
            'open'=>$open!==null,
            'progress'=>$progress,
            'history'=>exam_history_for_lesson($userId,$selectedId),
        ];
        $latest=$course['exam']['history'][0] ?? null;
        if ($latest!==null && $latest['state']==='submitted') {
            $course['quiz_result']=['score'=>$latest['score'],'answers'=>[]];
            $course['exam']['latest']=$latest;
        }
    }
    if ($course['quiz']) $course['quiz']['result']=$course['quiz_result'];
    return $course;
}
function dashboard_course_progress(int $userId): ?array {
    $course=q("SELECT c.id FROM courses c INNER JOIN enrollments e ON e.course_slug=c.slug WHERE e.user_id=? AND c.status='published' ORDER BY e.created_at DESC,c.id DESC LIMIT 1",[$userId])->fetch();
    return $course ? dashboard_course_progress_for_course($userId,(int)$course['id']) : null;
}
function dashboard_active_lesson(int $userId,array $courseProgress): array {
    $lessons=q("SELECT id,title,position FROM lessons WHERE course_id=? AND status='published' ORDER BY position ASC,id ASC",[$courseProgress['id']])->fetchAll();
    if (!$lessons) return ['course_status'=>$courseProgress['status'],'lesson'=>null,'lesson_status'=>null];
    $rows=q("SELECT p.id,p.lesson_id,p.last_position,p.completed,p.updated_at FROM lesson_progress p INNER JOIN lessons l ON l.id=p.lesson_id WHERE p.user_id=? AND l.course_id=? AND l.status='published' ORDER BY p.updated_at DESC,p.id DESC",[$userId,$courseProgress['id']])->fetchAll();
    $progress=[]; $active=null; $latestCompleted=null;
    foreach ($rows as $row) {
        $id=(int)$row['lesson_id'];
        if (isset($progress[$id])) continue;
        $progress[$id]=$row;
        if (in_array($id,$courseProgress['verified_lessons'],true) && $latestCompleted===null) $latestCompleted=$id;
        if (!in_array($id,$courseProgress['verified_lessons'],true) && progress_number($row['last_position'])!==null && $active===null) $active=$id;
    }
    if ($courseProgress['status']==='completed') {
        foreach ($lessons as $lesson) if ((int)$lesson['id']===$latestCompleted) return ['course_status'=>'completed','lesson'=>$lesson,'lesson_status'=>'completed'];
        return ['course_status'=>'completed','lesson'=>null,'lesson_status'=>null];
    }
    if ($active!==null) foreach ($lessons as $lesson) if ((int)$lesson['id']===$active) return ['course_status'=>$courseProgress['status'],'lesson'=>$lesson,'lesson_status'=>'in_progress'];
    $completedPosition=null;
    foreach ($lessons as $lesson) if ((int)$lesson['id']===$latestCompleted) $completedPosition=(int)$lesson['position'];
    $next=null;
    foreach ($lessons as $lesson) {
        if (in_array((int)$lesson['id'],$courseProgress['verified_lessons'],true)) continue;
        if ($next===null) $next=$lesson;
        if ($completedPosition!==null && (int)$lesson['position']>$completedPosition) return ['course_status'=>$courseProgress['status'],'lesson'=>$lesson,'lesson_status'=>'not_started'];
    }
    return ['course_status'=>$courseProgress['status'],'lesson'=>$next,'lesson_status'=>$next?'not_started':null];
}
function course_duration_minutes(array $course): ?int {
    if ($course['estimated_duration_minutes']!==null) return (int)$course['estimated_duration_minutes'];
    $durations=array_column($course['lessons'],'duration_minutes');
    return $durations && !in_array(null,$durations,true) ? (int)array_sum($durations) : null;
}
function course_workspace_selection(?array $course,string $requested): array {
    if (!$course || !$course['lessons']) return ['current'=>null,'index'=>-1,'previous'=>null,'next'=>null];
    $index=0;
    if ($requested!=='') {
        $lessonId=filter_var($requested,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
        if ($lessonId===false || $lessonId===null) return ['current'=>null,'index'=>-1,'previous'=>null,'next'=>null];
        $index=-1;
        foreach ($course['lessons'] as $i=>$lesson) if ((int)$lesson['id']===$lessonId) { $index=$i; break; }
        if ($index<0) return ['current'=>null,'index'=>-1,'previous'=>null,'next'=>null];
    }
    return ['current'=>$course['lessons'][$index],'index'=>$index,'previous'=>$course['lessons'][$index-1] ?? null,'next'=>$course['lessons'][$index+1] ?? null];
}
function url(string $path=''): string { return '/'.ltrim($path,'/'); }
function plan_for(array $u): string {
    $row=q("SELECT plan FROM subscriptions WHERE user_id=? AND status='active' AND starts_at<=? AND expires_at>? ORDER BY expires_at DESC LIMIT 1",[$u['id'],gmdate('Y-m-d H:i:s'),gmdate('Y-m-d H:i:s')])->fetch();
    return $row && isset(PLANS[$row['plan']]) ? $row['plan'] : 'free';
}
// Course access is only a purchase (or a free course). A plan never unlocks a
// paid course, so this helper reports the same rule for every plan and exists
// for callers that only know the plan name.
function can_course(string $slug, string $plan): bool {
    if (!COMMERCE_ENABLED) return false;
    return entitlement_course_tier($slug)==='free';
}
// The full check for a signed-in learner: only a purchase unlocks a paid course.
function user_can_course(?array $user,string $slug): bool {
    if (!$user || empty($user['id'])) return false;
    return entitlement_can_course($user,$slug);
}
function nova_answer(array $messages): ?string {
    $key=config_value('AVALAI_API_KEY');
    if (!$key || !function_exists('curl_init')) return null;
    $ch=curl_init('https://api.avalai.ir/v1/chat/completions');
    curl_setopt_array($ch,[
        CURLOPT_POST=>true, CURLOPT_RETURNTRANSFER=>true, CURLOPT_FOLLOWLOCATION=>false,
        CURLOPT_CONNECTTIMEOUT=>5, CURLOPT_TIMEOUT=>35,
        CURLOPT_HTTPHEADER=>['Content-Type: application/json','Authorization: Bearer '.$key],
        CURLOPT_POSTFIELDS=>json_encode(['model'=>config_value('AVALAI_MODEL') ?: 'gpt-6-astra','messages'=>$messages,'max_tokens'=>700],JSON_THROW_ON_ERROR),
    ]);
    $body=curl_exec($ch);
    $status=curl_getinfo($ch,CURLINFO_HTTP_CODE);
    curl_close($ch);
    if ($body===false || $status<200 || $status>=300 || strlen($body)>1048576) return null;
    $data=json_decode($body,true);
    $answer=$data['choices'][0]['message']['content'] ?? null;
    return is_string($answer) && trim($answer)!=='' ? mb_substr(trim($answer),0,6000) : null;
}
function progress_response(int $status,array $body): void {
    http_response_code($status); header('Content-Type: application/json; charset=utf-8'); echo json_encode($body,JSON_THROW_ON_ERROR); exit;
}
function authorized_progress_lesson(int $userId,int $lessonId): bool {
    $lesson=q("SELECT l.id FROM lessons l INNER JOIN courses c ON c.id=l.course_id INNER JOIN enrollments e ON e.course_slug=c.slug AND e.user_id=? WHERE l.id=? AND l.status='published' AND c.status='published'",[$userId,$lessonId])->fetch();
    if (!$lesson) return false;
    $slug=q('SELECT c.slug FROM lessons l JOIN courses c ON c.id=l.course_id WHERE l.id=?',[$lessonId])->fetchColumn();
    return user_can_course(['id'=>$userId],$slug);
}
function progress_number(mixed $value): ?float {
    if ($value===null || $value==='' || !is_numeric($value)) return null;
    $number=(float)$value;
    return is_finite($number) && $number>=0 ? $number : null;
}
function lesson_progress_for_user(array $u,string $requestedLesson): void {
    $lessonId=filter_var($requestedLesson,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
    if ($lessonId===false || $lessonId===null) progress_response(404,['error'=>'Lesson پیدا نشد یا دسترسی ندارید.']);
    try {
        if (!authorized_progress_lesson((int)$u['id'],$lessonId)) progress_response(404,['error'=>'Lesson پیدا نشد یا دسترسی ندارید.']);
        $progress=q('SELECT lesson_id,last_position,watched_seconds,percentage,completed,status,completed_at,quiz_version FROM lesson_progress WHERE user_id=? AND lesson_id=?',[$u['id'],$lessonId])->fetch();
        if ($progress) $progress['completed']=verified_lesson_completion($progress,lesson_quiz_for_lesson($lessonId)) ? 1 : 0;
    } catch (Throwable $e) {
        progress_response(500,['error'=>'دریافت پیشرفت انجام نشد.']);
    }
    progress_response(200,$progress ? (function () use ($progress) {
        $position=progress_number($progress['last_position']);
        return [
            'lesson_id'=>(int)$progress['lesson_id'],
            'last_position'=>$position,
            'watched_seconds'=>progress_number($progress['watched_seconds']),
            'percentage'=>progress_number($progress['percentage']),
            'completed'=>(bool)$progress['completed'],
            'position_valid'=>$position!==null,
            'progress_status'=>$position===null?'invalid':'valid'
        ];
    })() : ['lesson_id'=>$lessonId,'last_position'=>0,'watched_seconds'=>0,'percentage'=>0,'completed'=>false,'position_valid'=>true,'progress_status'=>'missing']);
}
function lesson_quiz_for_lesson(int $lessonId): ?array {
    $row=q('SELECT pass_percent,questions_json FROM lesson_quizzes WHERE lesson_id=?',[$lessonId])->fetch();
    if (!$row) return null;
    $pass=(int)$row['pass_percent'];
    $questions=json_decode($row['questions_json'],true);
    if ($pass<1 || $pass>100 || !is_array($questions) || !$questions || array_keys($questions)!==range(0,count($questions)-1)) return null;
    foreach ($questions as $question) {
        if (!is_array($question) || !is_string($question['prompt'] ?? null) || trim($question['prompt'])==='') return null;
        $options=$question['options'] ?? null;
        if (!is_array($options) || count($options)<2 || array_keys($options)!==range(0,count($options)-1)) return null;
        foreach ($options as $option) if (!is_string($option) || trim($option)==='') return null;
        if (!is_int($question['correct'] ?? null) || $question['correct']<0 || $question['correct']>=count($options)) return null;
    }
    return ['pass_percent'=>$pass,'questions'=>$questions];
}
function lesson_quiz_passed(array $quiz,array $answers): ?bool {
    if (count($answers)!==count($quiz['questions'])) return null;
    $correct=0;
    foreach ($quiz['questions'] as $i=>$question) {
        $answer=$answers[$i] ?? null;
        if (!is_string($answer) || !preg_match('/^(0|[1-9][0-9]*)$/D',$answer) || (int)$answer>=count($question['options'])) return null;
        if ((int)$answer===$question['correct']) $correct++;
    }
    // One threshold for the whole product, whatever a stored quiz says.
    return $correct*100 >= EXAM_PASS_PERCENT*count($quiz['questions']);
}
// Single source of truth for lead stages: ordered stages and their thresholds.
const LEAD_STAGES = [
    ['stage'=>'registered','label'=>'Registered','threshold'=>0.0],
    ['stage'=>'verified','label'=>'Verified','threshold'=>0.0],
    ['stage'=>'qualified','label'=>'Qualified','threshold'=>50.0],
    ['stage'=>'high_intent','label'=>'High Intent','threshold'=>100.0],
];
function dashboard_course_progress_for_course(int $userId,int $courseId): ?array {
    $course=q("SELECT c.id,c.slug,c.title FROM courses c INNER JOIN enrollments e ON e.course_slug=c.slug AND e.user_id=? WHERE c.id=? AND c.status='published'",[$userId,$courseId])->fetch();
    if (!$course) return null;
    $lessons=q("SELECT l.id,p.completed,p.status,p.completed_at,p.quiz_version FROM lessons l LEFT JOIN lesson_progress p ON p.lesson_id=l.id AND p.user_id=? WHERE l.course_id=? AND l.status='published'",[$userId,$course['id']])->fetchAll();
    $total=count($lessons); $completed=0; $verified=[];
    foreach ($lessons as $lesson) {
        if (verified_lesson_completion($lesson,lesson_quiz_for_lesson((int)$lesson['id']))) {
            $completed++;
            $verified[]=(int)$lesson['id'];
        }
    }
    $status=$total>0 && $completed===$total ? 'completed' : ($completed>0 ? 'in_progress' : 'not_started');
    return ['id'=>(int)$course['id'],'title'=>$course['title'],'slug'=>$course['slug'],'total'=>$total,'completed'=>$completed,'remaining'=>$total-$completed,'percentage'=>$total ? round($completed/$total*100,1) : 0,'status'=>$status,'verified_lessons'=>$verified];
}
function lead_progress_summary(int $userId): ?array {
    $courses=q("SELECT c.id FROM courses c INNER JOIN enrollments e ON e.course_slug=c.slug AND e.user_id=? WHERE c.status='published' ORDER BY c.id ASC",[$userId])->fetchAll();
    $best=null;
    foreach ($courses as $course) {
        $progress=dashboard_course_progress_for_course($userId,(int)$course['id']);
        if ($progress===null || $progress['total']===0) continue;
        $percentage=$progress['completed']/$progress['total']*100;
        if ($best===null || $percentage>$best['percentage']) $best=array_replace($progress,['percentage'=>$percentage]);
    }
    return $best;
}
function lead_progress_percentage(int $userId): ?float {
    $progress=lead_progress_summary($userId);
    return $progress['percentage'] ?? null;
}
function lead_stage_for_user(int $userId): ?array {
    $user=q('SELECT phone_verified_at FROM users WHERE id=?',[$userId])->fetch();
    if (!$user) return null;
    $percentage=null;
    // While SMS is off every account is unverified, so its own password stands in for the phone check.
    if ($user['phone_verified_at']!==null || !SMS_VERIFICATION_ENABLED) {
        $index=1;
        $percentage=lead_progress_percentage($userId);
        if ($percentage!==null) foreach (LEAD_STAGES as $i=>$rule) if ($i>=2 && $percentage>=$rule['threshold']) $index=$i;
    }
    return ['stage'=>LEAD_STAGES[$index]['stage'],'label'=>LEAD_STAGES[$index]['label'],'index'=>$index,'percentage'=>$percentage];
}
function record_learning_event_once(int $userId,string $eventName,string $key,int $id,array $metadata): void {
    foreach (q('SELECT metadata FROM activities WHERE user_id=? AND event_name=?',[$userId,$eventName])->fetchAll() as $event) {
        $stored=json_decode((string)$event['metadata'],true);
        if (is_array($stored) && ($stored[$key] ?? null)===$id) return;
    }
    record_activity_event($userId,$eventName,$metadata);
}
function course_lessons_complete(int $userId,int $courseId): bool {
    $lessons=q("SELECT l.id,p.completed,p.status,p.completed_at,p.quiz_version FROM lessons l LEFT JOIN lesson_progress p ON p.lesson_id=l.id AND p.user_id=? WHERE l.course_id=? AND l.status='published'",[$userId,$courseId])->fetchAll();
    if (!$lessons) return false;
    foreach ($lessons as $lesson) if (!verified_lesson_completion($lesson,lesson_quiz_for_lesson((int)$lesson['id']))) return false;
    return true;
}
function submit_lesson_quiz(array $u): void {
    $lessonId=filter_var($_POST['lesson_id'] ?? '',FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
    if ($lessonId===false || $lessonId===null || !authorized_progress_lesson((int)$u['id'],$lessonId)) progress_response(404,['error'=>'Lesson پیدا نشد یا دسترسی ندارید.']);
    $course=q('SELECT c.id,c.slug FROM lessons l INNER JOIN courses c ON c.id=l.course_id WHERE l.id=?',[$lessonId])->fetch();
    $target='dashboard/course/'.$course['slug'].'?lesson='.$lessonId;
    $quiz=lesson_quiz_for_lesson($lessonId);
    if ($quiz===null) { flash('آزمون معتبر برای این درس منتشر نشده است.','error'); redirect($target); }
    $answers=$_POST['answers'] ?? null;
    $passed=is_array($answers) ? lesson_quiz_passed($quiz,$answers) : null;
    if ($passed===null) { flash('پاسخ‌های آزمون معتبر نیستند.','error'); redirect($target); }
    $userId=(int)$u['id']; $courseId=(int)$course['id'];
    $score=0;
    foreach ($quiz['questions'] as $i=>$question) if ((int)($answers[$i] ?? -1)===$question['correct']) $score++;
    $scorePercent=(int)round($score*100/count($quiz['questions']));
    $answersJson=json_encode(array_map('intval',$answers),JSON_THROW_ON_ERROR);
    // A verified completion is reported to the event engine after the learning
    // write has committed, never inside its transaction: the fact has to exist
    // before anything may act on it.
    $emitLesson=$emitCourse=false;
    $pdo=db();
    try {
        $pdo->beginTransaction();
        if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql') q('SELECT user_id FROM enrollments WHERE user_id=? AND course_slug=? FOR UPDATE',[$userId,$course['slug']]);
        else q('UPDATE enrollments SET created_at=created_at WHERE user_id=? AND course_slug=?',[$userId,$course['slug']]);
        record_learning_event_once($userId,'course_started','course_id',$courseId,['course_id'=>$courseId]);
        record_learning_event_once($userId,'lesson_started','lesson_id',$lessonId,['course_id'=>$courseId,'lesson_id'=>$lessonId]);
        if ($passed) {
            $at=gmdate('Y-m-d H:i:s');
            $version=hash('sha256',json_encode($quiz,JSON_THROW_ON_ERROR));
            if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql') q("INSERT INTO lesson_progress(user_id,lesson_id,completed,status,completed_at,quiz_version,quiz_score,quiz_answers) VALUES (?,?,1,'completed',?,?,?,?) ON DUPLICATE KEY UPDATE completed_at=IF(completed=1 AND completed_at IS NOT NULL,completed_at,VALUES(completed_at)),completed=1,status='completed',quiz_version=VALUES(quiz_version),quiz_score=VALUES(quiz_score),quiz_answers=VALUES(quiz_answers),updated_at=CURRENT_TIMESTAMP",[$userId,$lessonId,$at,$version,$scorePercent,$answersJson]);
            else q("INSERT INTO lesson_progress(user_id,lesson_id,completed,status,completed_at,quiz_version,quiz_score,quiz_answers) VALUES (?,?,1,'completed',?,?,?,?) ON CONFLICT(user_id,lesson_id) DO UPDATE SET completed_at=CASE WHEN lesson_progress.completed=1 AND lesson_progress.completed_at IS NOT NULL THEN lesson_progress.completed_at ELSE excluded.completed_at END,completed=1,status='completed',quiz_version=excluded.quiz_version,quiz_score=excluded.quiz_score,quiz_answers=excluded.quiz_answers,updated_at=CURRENT_TIMESTAMP",[$userId,$lessonId,$at,$version,$scorePercent,$answersJson]);
            $progress=q('SELECT completed,status,completed_at,quiz_version FROM lesson_progress WHERE user_id=? AND lesson_id=?',[$userId,$lessonId])->fetch();
            if (verified_lesson_completion($progress ?: null,lesson_quiz_for_lesson($lessonId))) {
                record_learning_event_once($userId,'lesson_completed','lesson_id',$lessonId,['course_id'=>$courseId,'lesson_id'=>$lessonId]);
                $emitLesson=true;
                if (course_lessons_complete($userId,$courseId)) { record_learning_event_once($userId,'course_completed','course_id',$courseId,['course_id'=>$courseId]); $emitCourse=true; }
            }
        } else {
            // A failed attempt still records the score and answers so the learner
            // can review exactly which questions were wrong.
            if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql') q("INSERT INTO lesson_progress(user_id,lesson_id,completed,status,quiz_score,quiz_answers) VALUES (?,?,0,'started',?,?) ON DUPLICATE KEY UPDATE quiz_score=VALUES(quiz_score),quiz_answers=VALUES(quiz_answers),updated_at=CURRENT_TIMESTAMP",[$userId,$lessonId,$scorePercent,$answersJson]);
            else q("INSERT INTO lesson_progress(user_id,lesson_id,completed,status,quiz_score,quiz_answers) VALUES (?,?,0,'started',?,?) ON CONFLICT(user_id,lesson_id) DO UPDATE SET quiz_score=excluded.quiz_score,quiz_answers=excluded.quiz_answers,updated_at=CURRENT_TIMESTAMP",[$userId,$lessonId,$scorePercent,$answersJson]);
        }
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        progress_response(500,['error'=>'ثبت وضعیت یادگیری انجام نشد.']);
    }
    if ($emitLesson) {
        gamification_emit_safe(['event_type'=>'learning.lesson_completed','user_id'=>$userId,'source_module'=>'learning','source_entity_type'=>'lesson','source_entity_id'=>$lessonId,'source_event_id'=>'lesson:'.$lessonId.':user:'.$userId,'payload'=>['course_id'=>$courseId,'lesson_id'=>$lessonId,'quiz_score'=>$scorePercent]]);
    }
    if ($emitCourse) {
        gamification_emit_safe(['event_type'=>'learning.course_completed','user_id'=>$userId,'source_module'=>'course','source_entity_type'=>'course','source_entity_id'=>$courseId,'source_event_id'=>'course:'.$courseId.':user:'.$userId,'payload'=>['course_id'=>$courseId]]);
    }
    if (!$passed) { flash('نمرهٔ شما '.fa($scorePercent).'٪ شد؛ برای قبولی به '.fa((int)$quiz['pass_percent']).'٪ نیاز دارید. می‌توانید دوباره تلاش کنید.','error'); redirect($target); }
    flash('آزمون را با نمرهٔ '.fa($scorePercent).'٪ گذراندید؛ درس تکمیل شد.'); redirect($target);
}
/* The exam endpoints. Each one answers JSON, and each one re-checks lesson
   access and attempt ownership before touching anything: the attempt id in the
   request is never trusted on its own. */
function exam_handle(string $path,array $u): void {
    $userId=(int)$u['id'];
    try {
        if ($path==='exam/start') {
            $lessonId=filter_var($_POST['lesson_id'] ?? '',FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
            if ($lessonId===false || $lessonId===null || !authorized_progress_lesson($userId,(int)$lessonId)) progress_response(404,['error'=>'درس پیدا نشد یا دسترسی ندارید.']);
            $retake=($_POST['retake'] ?? '')==='1';
            // A retake never reopens the finished attempt: it starts a new one
            // beside it, and only after there is a finished attempt to retake.
            if ($retake && exam_attempt_count($userId,(int)$lessonId)===0) progress_response(409,['error'=>'برای شرکت مجدد، ابتدا یک آزمون را کامل کنید.']);
            $attempt=exam_start_attempt($userId,(int)$lessonId,$retake);
            progress_response(200,exam_state_payload($userId,(int)$attempt['id']));
        }
        if ($path==='exam/state') {
            $attemptId=filter_var($_POST['attempt_id'] ?? '',FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
            if ($attemptId===false || $attemptId===null) progress_response(422,['error'=>'شناسهٔ آزمون معتبر نیست.']);
            progress_response(200,exam_state_payload($userId,(int)$attemptId));
        }
        // exam/answer
        $attemptId=filter_var($_POST['attempt_id'] ?? '',FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
        $position=filter_var($_POST['position'] ?? '',FILTER_VALIDATE_INT,['options'=>['min_range'=>0]]);
        $questionId=(string)($_POST['question_id'] ?? '');
        $optionId=(string)($_POST['option_id'] ?? '');
        if ($attemptId===false || $attemptId===null || $position===false || $position===null || !preg_match('/^q[0-9]{1,4}$/D',$questionId) || !preg_match('/^o[0-9]{1,4}$/D',$optionId)) {
            progress_response(422,['error'=>'پاسخ ارسال‌شده معتبر نیست.']);
        }
        progress_response(200,exam_submit_answer($userId,(int)$attemptId,(int)$position,$questionId,$optionId));
    } catch (DomainException $e) {
        $status=$e->getCode()>=400 && $e->getCode()<=599 ? (int)$e->getCode() : 409;
        progress_response($status,['error'=>$e->getMessage()]);
    } catch (InvalidArgumentException $e) {
        progress_response(422,['error'=>$e->getMessage()]);
    } catch (Throwable $e) {
        progress_response(500,['error'=>'ثبت پاسخ آزمون انجام نشد؛ دوباره تلاش کنید.']);
    }
}
function save_lesson_progress(array $u): void {
    if (isset($_POST['quiz_submit'])) { submit_lesson_quiz($u); return; }
    $lessonId=filter_var($_POST['lesson_id'] ?? '',FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
    $completed=filter_var($_POST['completed'] ?? null,FILTER_VALIDATE_BOOLEAN,FILTER_NULL_ON_FAILURE);
    $watched=progress_number($_POST['watched_seconds'] ?? null);
    $position=progress_number($_POST['last_position'] ?? null);
    $percentage=progress_number($_POST['percentage'] ?? null);
    if ($lessonId===false || $lessonId===null || $watched===null || $position===null || $percentage===null || $completed===null || $percentage>100) progress_response(422,['error'=>'اطلاعات پیشرفت معتبر نیست.']);
    if (!authorized_progress_lesson((int)$u['id'],$lessonId)) progress_response(404,['error'=>'Lesson پیدا نشد یا دسترسی ندارید.']);
    try {
        if ($completed) {
            $existing=q('SELECT completed,status,completed_at,quiz_version FROM lesson_progress WHERE user_id=? AND lesson_id=?',[$u['id'],$lessonId])->fetch();
            if (verified_lesson_completion($existing ?: null,lesson_quiz_for_lesson($lessonId))) progress_response(200,['saved'=>true]);
            progress_response(422,['error'=>'تکمیل درس بدون معیار تأییدشدهٔ سمت سرور قابل ثبت نیست.']);
        }
        if (db()->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql') q("INSERT INTO lesson_progress(user_id,lesson_id,watched_seconds,last_position,percentage) VALUES (?,?,?,?,?) ON DUPLICATE KEY UPDATE watched_seconds=GREATEST(watched_seconds,VALUES(watched_seconds)),last_position=VALUES(last_position),percentage=GREATEST(percentage,VALUES(percentage)),updated_at=CURRENT_TIMESTAMP",[$u['id'],$lessonId,$watched,$position,$percentage]);
        else q("INSERT INTO lesson_progress(user_id,lesson_id,watched_seconds,last_position,percentage) VALUES (?,?,?,?,?) ON CONFLICT(user_id,lesson_id) DO UPDATE SET watched_seconds=MAX(lesson_progress.watched_seconds,excluded.watched_seconds),last_position=excluded.last_position,percentage=MAX(lesson_progress.percentage,excluded.percentage),updated_at=CURRENT_TIMESTAMP",[$u['id'],$lessonId,$watched,$position,$percentage]);
    } catch (Throwable $e) {
        progress_response(500,['error'=>'ذخیره پیشرفت انجام نشد.']);
    }
    header('Content-Type: application/json; charset=utf-8'); echo json_encode(['saved'=>true],JSON_THROW_ON_ERROR); exit;
}
function handle_post(string $path): void {
    // The admin panel has its own CSRF token and its own POST paths; it claims
    // only admin/login, admin/setup and admin/logout and lets every other
    // admin/* form (course-save, lesson-save, quiz-save) fall through unchanged.
    if (admin_handle_post($path)) return;
    if (handle_auth_post($path)) return;
    // A signed-in owner posting to an admin path no module claims gets the
    // panel's own 404, not the student CSRF page: the panel has no student
    // session, and a 419 there would be a misleading answer to a real request.
    if (str_starts_with($path,'admin/')) {
        $owner=admin_current();
        if ($owner!==null) {
            admin_audit('admin.route.unknown','denied',$owner['id'],['path'=>$path,'method'=>'POST']);
            admin_page_not_found($owner,$path);
            exit;
        }
    }
    validate_csrf();
    if (str_starts_with($path,'api/support/')) support_api_post($path);
    if (str_starts_with($path,'workspace/category/')) project_category_post($path);
    // Tags, notes and tasks have their own handler: they answer JSON to the
    // page's own script and a redirect-plus-flash to a plain form, so both
    // paths run through the same validated operations.
    if (in_array($path,['workspace/tags','workspace/notes','workspace/tasks'],true)) pp_post($path);
    if (str_starts_with($path,'darycheh/admin/')) dr_admin_post($path);
    if (str_starts_with($path,'darycheh/')) dr_api($path);
    if (str_starts_with($path,'workspace/')) ws_post($path);
    if ($path==='contact/send') {
        // Every field is validated here, not only in the browser: the form is
        // public, so a hand-crafted POST must fail the same way a bad one does.
        $name=trim((string)($_POST['name'] ?? ''));
        $email=trim((string)($_POST['email'] ?? ''));
        $phone=contact_normalize_phone((string)($_POST['phone'] ?? ''));
        $category=trim((string)($_POST['category'] ?? ''));
        $subject=trim((string)($_POST['subject'] ?? ''));
        $message=trim((string)($_POST['message'] ?? ''));
        $invalid=mb_strlen($name)<2 || mb_strlen($name)>100
            || mb_strlen($phone)!==11 || !str_starts_with($phone,'09')
            || ($email!=='' && (!filter_var($email,FILTER_VALIDATE_EMAIL) || mb_strlen($email)>255))
            || !in_array($category,CONTACT_CATEGORIES,true)
            || mb_strlen($subject)<3 || mb_strlen($subject)>180
            || mb_strlen($message)<10 || mb_strlen($message)>3000;
        if ($invalid) { flash('لطفاً نام، شمارهٔ موبایل، دستهٔ درخواست، موضوع و متن پیام را کامل و درست وارد کنید.','error'); redirect('contact#contact-support'); }
        // One message per minute per session, so a double submit or an impatient
        // refresh cannot fill the inbox.
        $last=(int)($_SESSION['contact_last_at'] ?? 0);
        if ($last>0 && time()-$last<60) { flash('پیام قبلی شما ثبت شده است؛ برای ارسال پیام تازه یک دقیقه صبر کنید.','error'); redirect('contact#contact-support'); }
        // Everything posted here belongs to the support section. A signed-in
        // visitor's message becomes a real ticket, so it appears in the panel's
        // support centre and in the owner's queue; a guest has no account to
        // own a ticket, so the message is stored where the support desk reads
        // guest messages instead of being sent to a separate inbox.
        $sender=user();
        if ($sender) {
            $categoryMap=[
                'مشکلات فنی'=>'technical',
                'مشکلات حساب کاربری'=>'account',
                'سؤالات آموزشی'=>'course',
                'سؤالات مربوط به دوره‌ها'=>'course',
                'پیشنهاد و انتقاد'=>'other',
                'همکاری و مشارکت'=>'other',
                'سایر موارد'=>'other',
            ];
            try {
                $created=ticket_create($sender,[
                    'subject'=>$subject,
                    'message'=>$message,
                    'category'=>$categoryMap[$category] ?? 'other',
                    'priority'=>'normal',
                ]);
                $_SESSION['contact_last_at']=time();
                $publicId=(string)($created['ticket']['public_id'] ?? '');
                flash('پیام شما به بخش پشتیبانی فرستاده شد'.($publicId!=='' ? '؛ شمارهٔ پیگیری '.$publicId : '').'.');
                redirect($publicId!=='' ? 'dashboard/support/t/'.$publicId : 'dashboard/support');
            } catch (TicketError $e) {
                flash($e->getMessage(),'error');
                redirect('contact#contact-support');
            }
        }
        q('INSERT INTO contact_messages(name,email,phone,category,subject,message) VALUES (?,?,?,?,?,?)',[$name,$email!==''?$email:'', $phone,$category,$subject,$message]);
        $_SESSION['contact_last_at']=time();
        // The row id is the only tracking reference a guest message has, so the
        // confirmation quotes it instead of inventing a ticket code.
        flash('پیام شما در بخش پشتیبانی ثبت شد؛ شمارهٔ پیگیری '.fa((int)db()->lastInsertId()).'.'); redirect('contact#contact-support');
    }
    if ($path==='cart/add' && !user()) {
        // A signed-out shopper who picks an item is sent to sign in first, then
        // comes back to the cart with the choice already saved.
        cart_add((string)($_POST['key'] ?? ''));
        $_SESSION['auth_return_to']='cart';
        flash('برای تکمیل خرید، ابتدا وارد حساب خود شوید.','success');
        redirect('login?next=cart');
    }
    if ($path==='cart/add') cart_add((string)($_POST['key'] ?? ''));
    if ($path==='cart/remove') cart_remove((string)($_POST['key'] ?? ''));
    if ($path==='cart/clear') cart_clear();
    if ($path==='course/review') {
        // A signed-out author is sent through the existing sign-in flow and
        // returns to the section they were writing in. The slug is checked
        // against a published row before it is stored as a destination, so the
        // login page can never be turned into an open redirect.
        $reviewSlug=trim((string)($_POST['course'] ?? ''));
        if (!user()) {
            $known=preg_match('/^[a-z0-9-]+$/D',$reviewSlug) && q("SELECT 1 FROM courses WHERE slug=? AND status='published'",[$reviewSlug])->fetchColumn();
            if ($known) $_SESSION['auth_return_to']='course/'.$reviewSlug.'#reviews';
            flash('برای ثبت نظر و امتیاز ابتدا وارد حساب خود شو.','success');
            redirect($known ? 'login?next='.rawurlencode('course/'.$reviewSlug) : 'login');
        }
        course_review_submit(require_user());
    }
    if ($path==='course/review/delete') {
        // The author removes their own review; an admin may remove any. The
        // permission is decided in the handler, against the row's real owner.
        if (!user()) { flash('برای حذف نظر ابتدا وارد حساب خود شو.','error'); redirect('login'); }
        course_review_delete(require_user());
    }
    if ($path==='payment/start' && !user()) {
        $selected=(string)($_POST['plan'] ?? ''); $key=(string)($_POST['request_key'] ?? '');
        if (!plan_is_available($selected) || $selected==='free' || !preg_match('/^[a-f0-9]{32}$/D',$key)) { flash('این پلن فعلاً برای خرید در دسترس نیست.','error'); redirect('courses#plans'); }
        $_SESSION['pending_plan_purchase']=['plan'=>$selected,'request_key'=>$key,'expires_at'=>time()+900];
        $_SESSION['auth_return_to']='payment/continue';
        redirect('login');
    }
    $u=require_user(); $plan=plan_for($u);
    if (glossary_admin_post($path)) return;
    if ($path==='admin/course-save' || $path==='admin/lesson-save' || $path==='admin/quiz-save') course_admin_save($path);
    if ($path==='progress/save') { save_lesson_progress($u); }
    if ($path==='exam/start' || $path==='exam/answer' || $path==='exam/state') exam_handle($path,$u);
    if ($path==='payment/start') payment_start($u);
    if ($path==='cart/checkout') payment_cart_start($u);
    if ($path==='payment/sandbox/confirm') payment_sandbox_confirm($u);
    if ($path==='payment/sandbox/cancel') payment_sandbox_cancel($u);
    if ($path==='payment/retry') {
        $order=q('SELECT * FROM payment_orders WHERE id=? AND user_id=?',[(int)($_POST['id'] ?? 0),$u['id']])->fetch();
        if (!$order || !$order['authority']) { http_response_code(404); exit; }
        try { $paid=payment_verify_order($order); flash($paid?'پرداخت تأیید و اشتراک فعال شد.':'پرداخت هنوز تأیید نشده است.',$paid?'success':'error'); }
        catch (PaymentError $e) { flash($e->getMessage(),'error'); }
        redirect('dashboard/payment-history');
    }
    if ($path==='profile/save') {
        $name=trim((string)($_POST['name'] ?? ''));
        if (mb_strlen($name)<2 || mb_strlen($name)>100) { flash('نام باید بین ۲ تا ۱۰۰ نویسه باشد.','error'); redirect('dashboard/profile'); }
        q('UPDATE users SET name=? WHERE id=?',[$name,$u['id']]); flash('پروفایل ذخیره شد.'); redirect('dashboard/profile');
    }
    if ($path==='courses/enroll') {
        $slug=trim((string)($_POST['slug'] ?? ''));
        $course=q("SELECT slug FROM courses WHERE slug=? AND status='published'",[$slug])->fetch();
        if (!$course) { http_response_code(404); exit; }
        if (!user_can_course($u,$slug)) { flash('برای دسترسی به این دوره، ابتدا آن را از صفحهٔ دوره به سبد خرید اضافه کنید.','error'); redirect('course/'.$slug); }
        if (db()->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql') q('INSERT IGNORE INTO enrollments(user_id,course_slug) VALUES (?,?)',[$u['id'],$slug]);
        else q('INSERT OR IGNORE INTO enrollments(user_id,course_slug) VALUES (?,?)',[$u['id'],$slug]);
        flash('دوره به مسیر یادگیری شما اضافه شد.'); redirect('dashboard/learning');
    }
    if ($path==='projects/start') {
        $index=filter_var($_POST['index'] ?? '',FILTER_VALIDATE_INT);
        if ($index===false || $index<0 || !isset(PROJECTS[$index])) { http_response_code(404); exit; }
        // The plan is decided here, not by which button the page rendered: a
        // direct POST to an advanced project is refused the same way.
        if (!entitlement_can_project($u,(int)$index)) { flash('این پروژه برای حساب رایگان باز نیست؛ با پلن پرو در دسترس است.','error'); redirect('project/'.$index); }
        try { $workspaceId=ws_create((int)$u['id'],0,PROJECTS[$index]['title'],100+$index,lp_starter(PROJECTS[$index])); }
        catch (InvalidArgumentException $e) { flash($e->getMessage(),'error'); redirect('project/'.$index); }
        redirect('dashboard/workspace/'.$workspaceId);
    }
    // Publishing. The service owns every rule — the limits, the rate, the
    // account state and the duplicate key — so a hand-crafted request meets
    // exactly what the form meets. A refusal re-renders the form with what the
    // author typed, so nothing is lost.
    if ($path==='community/create') {
        try {
            $created=community_post_create((int)$u['id'],$_POST,community_post_image_upload($_FILES['image'] ?? null));
        } catch (CommunityPostError $e) {
            // The refusal returns to the panel form with everything the author
            // typed and one message per field. A redirect keeps the panel shell
            // and makes a refresh harmless.
            $_SESSION['community_compose_draft']=[
                'values'=>[
                    'title'=>(string)($_POST['title'] ?? ''),
                    'body'=>(string)($_POST['body'] ?? ''),
                    'kind'=>(string)($_POST['kind'] ?? 'discussion'),
                    'category'=>(string)($_POST['category'] ?? 'general'),
                ],
                'errors'=>$e->fields,
                'message'=>$e->getMessage(),
                'status'=>$e->status,
            ];
            redirect('dashboard/community/new');
        }
        flash($created['duplicate'] ? 'این پست قبلاً ثبت شده بود؛ همان پست باز شد.' : 'پست شما منتشر شد و در فید انجمن دیده می‌شود.');
        redirect('community/post/'.$created['id']);
    }
    // Saving an edit. The post page's inline form asks for JSON and updates the
    // page in place; the full edit page posts normally and returns to the post.
    if ($path==='community/post-update') {
        $postId=(int)(filter_var($_POST['post_id'] ?? '',FILTER_VALIDATE_INT) ?: 0);
        $ajax=(($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '')==='community-post-edit');
        try {
            $updated=community_post_update((int)$u['id'],$postId,$_POST,community_post_image_upload($_FILES['image'] ?? null),!empty($_POST['remove_image']));
        } catch (CommunityPostError $e) {
            if ($ajax) {
                http_response_code($e->status);
                header('Content-Type: application/json; charset=utf-8');
                echo json_encode(['ok'=>false,'error'=>$e->getMessage(),'fields'=>$e->fields],JSON_UNESCAPED_UNICODE);
                exit;
            }
            http_response_code(in_array($e->status,[401,403,410],true) ? $e->status : 422);
            $row=community_post_row($postId);
            head_page('ویرایش پست',''); notice();
            echo $row!==null
                ? community_compose_view($row,$u,array_merge($row,$_POST),$e->fields,$e->getMessage(),$e->status)
                : community_compose_error_view('این پست قابل ویرایش نیست',$e->getMessage(),'community/feed','بازگشت به فید');
            foot_page();
            exit;
        }
        $post=$updated['post'];
        if ($ajax) {
            $kindLabel=COMMUNITY_POST_KINDS[$post['kind']] ?? COMMUNITY_POST_KINDS['discussion'];
            $categoryLabel=COMMUNITY_POST_CATEGORIES[$post['category']] ?? COMMUNITY_POST_CATEGORIES['general'];
            $imageUrl=community_post_image_url((string)$post['image']);
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode([
                'ok'=>true,
                'title'=>(string)$post['title'],
                'body_html'=>nl2br(h((string)$post['body'])),
                'kind'=>(string)$post['kind'],
                'kind_label'=>$kindLabel,
                'is_question'=>$post['kind']==='question',
                'category'=>(string)$post['category'],
                'category_label'=>$categoryLabel,
                'image_html'=>$imageUrl!==null ? '<figure class="cp-post__figure"><img src="'.h($imageUrl).'" alt="تصویر پست" loading="lazy" decoding="async"></figure>' : '',
                'updated_label'=>$post['updated_at']!==null ? 'ویرایش‌شده' : '',
                'updated_title'=>$post['updated_at']!==null ? jdate((string)$post['updated_at']) : '',
            ],JSON_UNESCAPED_UNICODE);
            exit;
        }
        flash('تغییرات پست ذخیره شد.');
        redirect('community/post/'.$postId);
    }
    if ($path==='admin/activate') {
        require_admin();
        if (!COMMERCE_ENABLED) { http_response_code(403); exit('فعال‌سازی اشتراک و پرداخت موقتاً غیرفعال است.'); }
        $phone=normalized_phone((string)($_POST['phone'] ?? '')); $selected=(string)($_POST['plan'] ?? '');
        if (!$phone || !isset(PLANS[$selected]) || $selected==='free') { flash('شماره و پلن معتبر وارد کنید.','error'); redirect('dashboard/subscriptions'); }
        $target=q('SELECT id FROM users WHERE phone=?',[$phone])->fetch();
        if (!$target) { flash('کاربر باید ابتدا با شماره خود ثبت‌نام کرده باشد.','error'); redirect('dashboard/subscriptions'); }
        q("UPDATE subscriptions SET status='expired' WHERE user_id=? AND status='active'",[$target['id']]);
        q('INSERT INTO subscriptions(user_id,plan,status,starts_at,expires_at) VALUES (?,?,\'active\',?,?)',[$target['id'],$selected,gmdate('Y-m-d H:i:s'),entitlement_period_end(time())]);
        flash('اشتراک '.fa(BILLING_PERIOD_DAYS).' روزه فعال شد.'); redirect('dashboard/subscriptions');
    }
    if ($path==='challenges/start') {
        $index=filter_var($_POST['index'] ?? '',FILTER_VALIDATE_INT);
        if ($index===false || !isset(CHALLENGES[$index])) { http_response_code(404); exit; }
        if (db()->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql') q("INSERT INTO challenge_progress(user_id,challenge_index,status) VALUES (?,?,'started') ON DUPLICATE KEY UPDATE status='started'",[$u['id'],$index]);
        else q("INSERT INTO challenge_progress(user_id,challenge_index,status) VALUES (?,?,'started') ON CONFLICT(user_id,challenge_index) DO UPDATE SET status='started'",[$u['id'],$index]);
        flash('چالش به فهرست شما اضافه شد.'); redirect('dashboard/challenges');
    }
    // The post page's three writes. They are answered as JSON for the page's
    // own script and as a redirect for a form posted without it; both go
    // through the same service, so neither path can skip a rule.
    if ($path==='community/comment-add' || $path==='community/comment-edit' || $path==='community/comment-delete') {
        $ajax=(($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '')==='community-thread');
        $postId=(int)(filter_var($_POST['post_id'] ?? '',FILTER_VALIDATE_INT) ?: 0);
        $returnTo=$postId>0 ? 'community/post/'.$postId : 'community/feed';
        try {
            if ($path==='community/comment-add') {
                if ($postId<=0) throw new CommunityThreadError('پست انتخاب‌شده معتبر نیست.',404);
                $parentRaw=$_POST['parent_id'] ?? '';
                $parentId=($parentRaw==='' || $parentRaw===null) ? null : (int)(filter_var($parentRaw,FILTER_VALIDATE_INT) ?: 0);
                if ($parentId!==null && $parentId<=0) throw new CommunityThreadError('نظری که می‌خواهید به آن پاسخ دهید معتبر نیست.',404);
                $body=community_comment_body($_POST['body'] ?? '');
                $comment=community_comment_add((int)$u['id'],$postId,$parentId,$body);
                $html=$comment['parent_id']!==null
                    ? community_thread_reply($comment,$postId)
                    : community_thread_comment($comment,$postId,$u,$returnTo);
                if ($ajax) {
                    header('Content-Type: application/json; charset=utf-8');
                    header('Cache-Control: private, no-store');
                    echo json_encode(['ok'=>true,'html'=>$html,'id'=>(int)$comment['id'],'parent_id'=>$comment['parent_id']],JSON_UNESCAPED_UNICODE);
                    exit;
                }
                flash($comment['parent_id']!==null ? 'پاسخ شما ثبت شد.' : 'نظر شما ثبت شد.');
                redirect($returnTo.'#cp-'.($comment['parent_id']!==null ? 'reply-' : 'comment-').(int)$comment['id']);
            }
            $commentId=(int)(filter_var($_POST['comment_id'] ?? '',FILTER_VALIDATE_INT) ?: 0);
            if ($commentId<=0) throw new CommunityThreadError('نظر انتخاب‌شده معتبر نیست.',404);
            if ($path==='community/comment-edit') {
                $body=community_comment_body($_POST['body'] ?? '');
                $row=community_comment_edit((int)$u['id'],$commentId,$body);
                if ($ajax) {
                    // Only the text and its edit stamp travel back: the branch
                    // under the comment stays exactly as it is on screen.
                    header('Content-Type: application/json; charset=utf-8');
                    header('Cache-Control: private, no-store');
                    echo json_encode(['ok'=>true,'id'=>$commentId,'body'=>(string)$row['body'],'updated_at'=>$row['updated_at']!==null ? (string)$row['updated_at'] : null,'parent_id'=>$row['parent_id']!==null ? (int)$row['parent_id'] : null],JSON_UNESCAPED_UNICODE);
                    exit;
                }
                flash('نظر شما ویرایش شد.');
                redirect($returnTo.'#cp-'.($row['parent_id']!==null ? 'reply-' : 'comment-').$commentId);
            }
            if (($_POST['confirm'] ?? '')!=='delete') throw new CommunityThreadError('حذف نظر را تأیید کنید.',422);
            $result=community_comment_delete((int)$u['id'],($u['role'] ?? '')==='admin',$commentId);
            if ($ajax) {
                header('Content-Type: application/json; charset=utf-8');
                header('Cache-Control: private, no-store');
                echo json_encode(['ok'=>true,'mode'=>$result['mode'],'id'=>$result['id'],'parent_id'=>$result['parent_id']],JSON_UNESCAPED_UNICODE);
                exit;
            }
            flash($result['mode']==='placeholder' ? 'نظر حذف شد؛ پاسخ‌های زیر آن باقی می‌مانند.' : 'نظر حذف شد.');
            redirect($returnTo);
        } catch (CommunityThreadError $e) {
            if ($ajax) {
                http_response_code($e->status);
                header('Content-Type: application/json; charset=utf-8');
                header('Cache-Control: private, no-store');
                echo json_encode(['ok'=>false,'error'=>$e->getMessage()],JSON_UNESCAPED_UNICODE);
                exit;
            }
            flash($e->getMessage(),'error');
            redirect($returnTo);
        }
    }
    if ($path==='community/comment') {
        // The panel's older comment box posts here. It now goes through the
        // same service as the post page, so the visibility rule, the suspension
        // gate, the throttle and the detection hook exist once instead of twice.
        $id=(int)(filter_var($_POST['post_id'] ?? '',FILTER_VALIDATE_INT) ?: 0);
        $body=trim((string)($_POST['body'] ?? ''));
        if (!$id) { flash('نظر معتبر وارد کنید.','error'); redirect('dashboard/community'); }
        try { community_comment_add((int)$u['id'],$id,null,$body); }
        catch (CommunityThreadError $e) {
            flash($e->getMessage(),'error');
            redirect($e->status===404 ? 'dashboard/community' : 'community/post/'.$id);
        }
        flash('نظر شما ثبت شد.'); redirect('community/post/'.$id);
    }
    // Follow and unfollow are one control: `active` says which state the
    // button is asking for, and the service decides whether the relationship
    // may exist at all. A page script gets JSON; a plain form gets a redirect.
    if ($path==='community/follow') {
        $target=(int)(filter_var($_POST['user_id'] ?? '',FILTER_VALIDATE_INT) ?: 0);
        $active=(string)($_POST['active'] ?? '1');
        $ajax=(($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '')==='community-follow');
        if (!in_array($active,['0','1'],true)) {
            if ($ajax) { http_response_code(422); header('Content-Type: application/json; charset=utf-8'); echo json_encode(['ok'=>false,'error'=>'درخواست معتبر نیست.'],JSON_UNESCAPED_UNICODE); exit; }
            http_response_code(422); exit('درخواست معتبر نیست.');
        }
        try {
            $state=follow_set((int)$u['id'],$target,$active==='1');
        } catch (FollowError $e) {
            if ($ajax) {
                http_response_code($e->status);
                header('Content-Type: application/json; charset=utf-8');
                echo json_encode(['ok'=>false,'error'=>$e->getMessage()],JSON_UNESCAPED_UNICODE);
                exit;
            }
            flash($e->getMessage(),'error');
            redirect(community_return_path($_POST['return_to'] ?? 'dashboard/community'));
        }
        if ($ajax) {
            header('Content-Type: application/json; charset=utf-8');
            header('Cache-Control: private, no-store');
            echo json_encode(['ok'=>true,'following'=>$state['following'],'followers'=>$state['followers']],JSON_UNESCAPED_UNICODE);
            exit;
        }
        flash($state['following'] ? 'این کاربر به فهرست دنبال‌شده‌ها اضافه شد.' : 'این کاربر از فهرست دنبال‌شده‌ها حذف شد.');
        redirect(community_return_path($_POST['return_to'] ?? 'dashboard/community'));
    }
    if ($path==='messages/send') {
        $recipient=filter_var($_POST['recipient'] ?? '',FILTER_VALIDATE_INT);
        $recipient=$recipient ? (int)$recipient : 0;
        $returnTo=(string)($_POST['return_to'] ?? '');
        $returnTo=preg_match('~^(member|messages)/[1-9][0-9]*$~D',$returnTo) && (int)substr($returnTo,strpos($returnTo,'/')+1)===$recipient ? $returnTo : ($recipient ? 'member/'.$recipient : 'messages');
        $result=message_send((int)$u['id'],$recipient,(string)($_POST['body'] ?? ''),(string)($_POST['form_token'] ?? ''));
        $_SESSION['message_notice']=$result ?? (message_peer_state((int)$u['id'],$recipient)==='request' ? 'request' : 'sent');
        redirect($returnTo);
    }
    if ($path==='messages/accept' || $path==='messages/decline') {
        $requester=filter_var($_POST['requester'] ?? '',FILTER_VALIDATE_INT);
        if (!$requester) { http_response_code(404); exit; }
        if ($path==='messages/accept') { message_accept((int)$requester,(int)$u['id']); $_SESSION['message_notice']='accepted'; }
        else q('DELETE FROM message_requests WHERE sender_id=? AND recipient_id=?',[$requester,$u['id']]);
        redirect('messages');
    }
    // The support pages' forms: the same services the JSON API calls, so a
    // reader whose script did not run can still take every action.
    if ($path==='tickets/close') {
        $publicId=trim((string)($_POST['ticket'] ?? ''));
        if (!support_public_id_valid($publicId)) { http_response_code(404); exit; }
        try { ticket_close($u,$publicId); flash('تیکت بسته شد.'); }
        catch (TicketError $e) { flash($e->getMessage(),'error'); }
        redirect('dashboard/support/t/'.$publicId);
    }
    if ($path==='tickets/reply') {
        $body=trim((string)($_POST['body'] ?? ''));
        $publicId=trim((string)($_POST['ticket'] ?? ''));
        if ($publicId==='') {
            $ticketId=filter_var($_POST['ticket_id'] ?? '',FILTER_VALIDATE_INT);
            $publicId=$ticketId ? (string)ticket_public_id_for_owner((int)$ticketId,(int)$u['id']) : '';
        }
        if (!support_public_id_valid($publicId)) { flash('تیکت معتبر انتخاب کنید.','error'); redirect('dashboard/support'); }
        try {
            ticket_message_add($u,$publicId,$body,(string)($_POST['request_key'] ?? ''));
            flash('پیام شما ارسال شد.');
        } catch (TicketError $e) {
            // The text is kept for the next render instead of being lost.
            if ($e->status===422) $_SESSION['support_draft']=['message'=>$body];
            flash($e->getMessage(),'error');
        }
        redirect('dashboard/support/t/'.$publicId);
    }
    if ($path==='tickets/read') {
        $publicId=trim((string)($_POST['ticket'] ?? ''));
        if (!support_public_id_valid($publicId)) { http_response_code(404); exit; }
        try { ticket_message_mark_read($u,$publicId); }
        catch (TicketError $e) { flash($e->getMessage(),'error'); }
        redirect('dashboard/support/t/'.$publicId);
    }
    if ($path==='tickets/reopen') {
        $publicId=trim((string)($_POST['ticket'] ?? ''));
        if (!support_public_id_valid($publicId)) { http_response_code(404); exit; }
        try { ticket_reopen($u,$publicId); flash('تیکت دوباره باز شد؛ می‌توانید پیام بنویسید.'); }
        catch (TicketError $e) { flash($e->getMessage(),'error'); }
        redirect('dashboard/support/t/'.$publicId);
    }
    if ($path==='community/report') {
        $contentType=(string)($_POST['content_type'] ?? '');
        $contentId=(int)(filter_var($_POST['content_id'] ?? '',FILTER_VALIDATE_INT) ?: 0);
        $postId=(int)(filter_var($_POST['post_id'] ?? '',FILTER_VALIDATE_INT) ?: 0);
        $returnTo=$postId>0 ? 'community/post/'.$postId : 'community/feed';
        try {
            $result=community_report_create((int)$u['id'],$contentType,$contentId,(string)($_POST['reason'] ?? ''),(string)($_POST['note'] ?? ''));
        } catch (CommunityModerationError $e) {
            flash($e->getMessage(),'error');
            redirect($returnTo);
        }
        flash($result['duplicate']
            ? 'شما قبلاً این محتوا را گزارش کرده‌اید؛ گزارش در حال بررسی است.'
            : 'گزارش شما ثبت شد و توسط تیم مدیریت بررسی می‌شود.');
        redirect($returnTo);
    }
    if ($path==='community/delete') {
        $id=filter_var($_POST['post_id'] ?? '',FILTER_VALIDATE_INT);
        if (!$id || ($_POST['confirm'] ?? '')!=='delete') { http_response_code(422); exit('حذف پست را تأیید کنید.'); }
        // A soft removal: the row and its comments stay, every public read
        // stops returning it, and the author may not reach it again.
        try { community_post_soft_delete((int)$u['id'],(int)$id,($u['role'] ?? '')==='admin'); }
        catch (CommunityPostError $e) { http_response_code($e->status); exit($e->getMessage()); }
        flash('پست از انجمن حذف شد.');
        $target=community_return_path($_POST['return_to'] ?? 'community/feed');
        // A removed post has no page left to return to; the feed is the honest
        // destination when the form was posted from the post itself.
        if (str_starts_with($target,'community/post/')) $target='community/feed';
        redirect($target);
    }
    if ($path==='account/delete') {
        if (($_POST['confirmation'] ?? '')!=='حذف حساب') { flash('برای تأیید، عبارت «حذف حساب» را وارد کنید.','error'); redirect('dashboard/profile'); }
        $attempts=(int)($_SESSION['delete_account_attempts'] ?? 0);
        if ($attempts>=5) { http_response_code(429); exit('تعداد تلاش‌ها بیش از حد مجاز است. دوباره وارد شوید.'); }
        $_SESSION['delete_account_attempts']=$attempts+1;
        $account=q('SELECT password_hash,role FROM users WHERE id=?',[$u['id']])->fetch();
        if (!$account || $account['role']!=='student') { http_response_code(403); exit('حذف حساب مدیریتی از این بخش مجاز نیست.'); }
        if (!password_verify((string)($_POST['password'] ?? ''),$account['password_hash'])) { flash('رمز عبور صحیح نیست؛ حساب حذف نشد.','error'); redirect('dashboard/profile'); }
        if (q('SELECT 1 FROM darycheh_drafts WHERE updated_by=? LIMIT 1',[$u['id']])->fetchColumn()) { flash('ابتدا از پشتیبانی بخواهید مسئولیت پیش‌نویس‌های مدیریتی قبلی شما را منتقل کند؛ حساب هنوز حذف نشده است.','error'); redirect('dashboard/profile'); }
        if (!delete_account((int)$u['id'])) { flash('ابتدا اجراهای فعال میزکار و دانلودهای در حال انجام را متوقف کنید؛ سپس دوباره حساب را حذف کنید.','error'); redirect('dashboard/profile'); }
        logout_user(); flash('حساب و داده‌های وابستهٔ شما حذف شد.'); redirect('login');
    }
    if ($path==='community/react') {
        $id=filter_var($_POST['post_id'] ?? '',FILTER_VALIDATE_INT); $kind=(string)($_POST['kind'] ?? '');
        if (!$id || !in_array($kind,['like','save'],true) || !q("SELECT id FROM community_posts WHERE id=? AND status='published' AND deleted_at IS NULL",[$id])->fetch()) { http_response_code(404); exit; }
        // The post page's own script asks for the new state; a plain form keeps
        // the redirect, so both paths work and neither needs the other.
        $ajax=(($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '')==='community-thread');
        $active=(string)($_POST['active'] ?? '1');
        if (!in_array($active,['0','1'],true)) { http_response_code(422); exit; }
        // Liking is a new interaction; removing one's own like stays allowed.
        if ($active==='1') {
            try { community_user_require_active((int)$u['id'],'پسندیدن محتوا'); }
            catch (CommunityModerationError $e) {
                if ($ajax) {
                    http_response_code(403);
                    header('Content-Type: application/json; charset=utf-8');
                    echo json_encode(['ok'=>false,'error'=>$e->getMessage()],JSON_UNESCAPED_UNICODE);
                    exit;
                }
                flash($e->getMessage(),'error'); redirect(community_return_path($_POST['return_to'] ?? 'community/feed'));
            }
        }
        if ($active==='0') q('DELETE FROM post_reactions WHERE post_id=? AND user_id=? AND kind=?',[$id,$u['id'],$kind]);
        elseif (db()->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql') q('INSERT IGNORE INTO post_reactions(post_id,user_id,kind) VALUES (?,?,?)',[$id,$u['id'],$kind]);
        else q('INSERT OR IGNORE INTO post_reactions(post_id,user_id,kind) VALUES (?,?,?)',[$id,$u['id'],$kind]);
        // A like is one row per member per post: the primary key refuses a
        // second one, and pressing it again is the same request in reverse.
        if ($ajax) {
            $count=(int)q('SELECT COUNT(*) FROM post_reactions WHERE post_id=? AND kind=?',[$id,$kind])->fetchColumn();
            header('Content-Type: application/json; charset=utf-8');
            header('Cache-Control: private, no-store');
            echo json_encode(['ok'=>true,'active'=>$active==='1','count'=>$count],JSON_UNESCAPED_UNICODE);
            exit;
        }
        redirect(community_return_path($_POST['return_to'] ?? ''));
    }
    // Gamification. The claim request names an achievement and nothing else:
    // the condition is re-evaluated from stored rows and the reward is read from
    // the catalogue, so a crafted request cannot buy XP. A short per-session
    // throttle keeps a script from hammering the write path.
    if ($path==='achievements/claim') {
        $now=time();
        $recent=[];
        foreach ((array)($_SESSION['achievement_rate'] ?? []) as $stamp) if (is_int($stamp) && $stamp>$now-60) $recent[]=$stamp;
        if (count($recent)>=12) {
            http_response_code(429);
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['ok'=>false,'error'=>'درخواست‌های زیادی ثبت شده است؛ کمی بعد دوباره تلاش کنید.'],JSON_UNESCAPED_UNICODE);
            exit;
        }
        $recent[]=$now;
        $_SESSION['achievement_rate']=$recent;
        try {
            $result=achievement_claim((int)$u['id'],trim((string)($_POST['key'] ?? '')));
        } catch (InvalidArgumentException $e) {
            http_response_code(422);
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['ok'=>false,'error'=>$e->getMessage()],JSON_UNESCAPED_UNICODE);
            exit;
        }
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        echo json_encode(['ok'=>true]+$result,JSON_UNESCAPED_UNICODE);
        exit;
    }
    // Featured specialist badges on the skill profile. The account is always
    // the signed-in one: no user id is read from the request, so a member
    // cannot select badges for someone else, and the backend accepts only
    // badges this account has actually earned. The form posts the checked
    // slugs plus an optional order number for each.
    if ($path==='badges/selected') {
        $rawSelected=$_POST['selected'] ?? [];
        $rawOrder=$_POST['order'] ?? [];
        $selected=is_array($rawSelected) ? $rawSelected : [$rawSelected];
        $orderMap=is_array($rawOrder) ? $rawOrder : [];
        $ordered=[]; $position=0;
        foreach ($selected as $position=>$key) {
            if (!is_string($key)) continue;
            $key=trim($key);
            if ($key==='') continue;
            $requested=is_string($orderMap[$key] ?? null) || is_int($orderMap[$key] ?? null) ? (int)$orderMap[$key] : 0;
            $ordered[]=['key'=>$key,'order'=>$requested>0 ? $requested : 1000+$position,'position'=>$position];
        }
        usort($ordered,static fn(array $a,array $b): int=>$a['order']<=>$b['order'] ?: $a['position']<=>$b['position']);
        $keys=array_map(static fn(array $item): string=>$item['key'],$ordered);
        try {
            $result=badge_selection_save((int)$u['id'],$keys);
        } catch (Throwable $e) {
            log_exception($e,'badges','selection',['detail'=>'Featured badge save failed']);
            flash('ذخیرهٔ نشان‌های منتخب ممکن نشد؛ دوباره تلاش کنید.','error');
            redirect('member/'.(int)$u['id'].'#featured-badges');
        }
        flash($result['message'],$result['ok'] ? 'success' : 'error');
        redirect('member/'.(int)$u['id'].'#featured-badges');
    }
    // Marking a notification read is resolved against the viewer's own rows in
    // notifications.php; a foreign id changes nothing and is not reported.
    if ($path==='notifications/read' || $path==='notifications/read-all') {
        $userId=(int)$u['id'];
        $marked=$path==='notifications/read-all'
            ? notifications_mark_all_read($userId)
            : (notification_mark_read($userId,trim((string)($_POST['kind'] ?? '')),(int)($_POST['id'] ?? 0)) ? 1 : 0);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        echo json_encode(['ok'=>true,'marked'=>$marked,'unread'=>notifications_feed($userId)['unread']],JSON_UNESCAPED_UNICODE);
        exit;
    }
    if ($path==='tickets/create') {
        $subject=trim((string)($_POST['subject'] ?? '')); $body=trim((string)($_POST['message'] ?? $_POST['body'] ?? ''));
        $priority=(string)($_POST['priority'] ?? 'normal'); $category=(string)($_POST['category'] ?? 'other');
        try {
            $created=ticket_create($u,['subject'=>$subject,'message'=>$body,'priority'=>$priority,'category'=>$category,'request_key'=>(string)($_POST['request_key'] ?? '')]);
            // A scriptless submit carries the files in the same form; they are
            // stored against the ticket that was just created.
            if (isset($_FILES['files'])) {
                try { ticket_attachment_upload($u,(string)$created['ticket']['public_id'],$_FILES['files']); }
                catch (TicketError $e) { flash($e->getMessage(),'error'); }
            }
            flash('تیکت شما ثبت شد؛ شمارهٔ پیگیری '.$created['ticket']['public_id'].'.');
            redirect('dashboard/support/t/'.$created['ticket']['public_id']);
        } catch (TicketError $e) {
            if ($e->status===422) $_SESSION['support_draft']=['subject'=>$subject,'message'=>$body,'category'=>support_category_code($category) ?? 'account','priority'=>support_priority_code($priority) ?? 'normal'];
            flash($e->getMessage(),'error');
        }
        redirect('dashboard/support/new');
    }
    if ($path==='profile/image') {
        $raw=null; $mime='';
        $cropped=trim((string)($_POST['cropped_image'] ?? ''));
        if ($cropped!=='') {
            if (!preg_match('~^data:image/(?:jpeg|png|webp);base64,([A-Za-z0-9+/=\s]+)$~D',$cropped,$match)) { flash('نسخهٔ برش‌خوردهٔ تصویر معتبر نیست.','error'); redirect('dashboard/profile'); }
            $raw=base64_decode($match[1],true);
            if ($raw===false) { flash('نسخهٔ برش‌خوردهٔ تصویر معتبر نیست.','error'); redirect('dashboard/profile'); }
            $mime=(new finfo(FILEINFO_MIME_TYPE))->buffer($raw);
        } elseif (isset($_FILES['profile_image']) && $_FILES['profile_image']['error']!==UPLOAD_ERR_NO_FILE) {
            $upload=$_FILES['profile_image'];
            if ($upload['error']!==UPLOAD_ERR_OK || $upload['size']>2097152 || !is_uploaded_file($upload['tmp_name'])) { flash('تصویر معتبر نیست؛ فایل JPG، PNG یا WebP تا حداکثر ۲ مگابایت انتخاب کنید.','error'); redirect('dashboard/profile'); }
            $raw=file_get_contents($upload['tmp_name']);
            $mime=(new finfo(FILEINFO_MIME_TYPE))->buffer($raw===false?'':$raw);
        }
        $types=['image/jpeg'=>'jpg','image/png'=>'png','image/webp'=>'webp'];
        if (!is_string($raw) || strlen($raw)>2097152 || !$raw || !isset($types[$mime]) || @getimagesizefromstring($raw)===false) { flash('تصویر معتبر نیست؛ فایل JPG، PNG یا WebP تا حداکثر ۲ مگابایت انتخاب کنید.','error'); redirect('dashboard/profile'); }
        $directory=dirname(__DIR__).'/public/uploads/profiles';
        if (!is_dir($directory) && !mkdir($directory,0750,true) && !is_dir($directory)) { flash('ذخیرهٔ تصویر ممکن نشد.','error'); redirect('dashboard/profile'); }
        $image=bin2hex(random_bytes(16)).'.'.$types[$mime];
        if (file_put_contents($directory.'/'.$image,$raw,LOCK_EX)!==strlen($raw)) { flash('ذخیرهٔ تصویر ممکن نشد.','error'); redirect('dashboard/profile'); }
        if (is_string($u['profile_image'] ?? null) && preg_match('/^[a-f0-9]{32}\.(?:jpg|jpeg|png|webp)$/',$u['profile_image'])) @unlink($directory.'/'.$u['profile_image']);
        q('UPDATE users SET profile_image=? WHERE id=?',[$image,$u['id']]);
        flash('تصویر پروفایل با موفقیت تغییر کرد.'); redirect('dashboard/profile');
    }
    if ($path==='profile/account') {
        $name=trim((string)($_POST['name'] ?? '')); $email=trim((string)($_POST['email'] ?? '')); $bio=trim((string)($_POST['bio'] ?? ''));
        if (mb_strlen($name)<2 || mb_strlen($name)>100 || mb_strlen($bio)>600 || ($email!=='' && !filter_var($email,FILTER_VALIDATE_EMAIL))) { flash('نام، معرفی کوتاه و ایمیل معتبر وارد کنید.','error'); redirect('dashboard/profile'); }
        $image=$u['profile_image'] ?? '';
        if (isset($_FILES['profile_image']) && $_FILES['profile_image']['error']!==UPLOAD_ERR_NO_FILE) {
            $upload=$_FILES['profile_image'];
            $mime=(new finfo(FILEINFO_MIME_TYPE))->file($upload['tmp_name']);
            $types=['image/jpeg'=>'jpg','image/png'=>'png','image/webp'=>'webp'];
            if ($upload['error']!==UPLOAD_ERR_OK || $upload['size']>2097152 || !is_uploaded_file($upload['tmp_name']) || !isset($types[$mime]) || @getimagesize($upload['tmp_name'])===false) { flash('تصویر معتبر نیست؛ فایل JPG، PNG یا WebP تا حداکثر ۲ مگابایت انتخاب کنید.','error'); redirect('dashboard/profile'); }
            $directory=dirname(__DIR__).'/public/uploads/profiles';
            if (!is_dir($directory) && !mkdir($directory,0750,true) && !is_dir($directory)) { flash('ذخیرهٔ تصویر ممکن نشد.','error'); redirect('dashboard/profile'); }
            $image=bin2hex(random_bytes(16)).'.'.$types[$mime];
            if (!move_uploaded_file($upload['tmp_name'],$directory.'/'.$image)) { flash('ذخیرهٔ تصویر ممکن نشد.','error'); redirect('dashboard/profile'); }
            if (is_string($u['profile_image'] ?? null) && preg_match('/^[a-f0-9]{32}\\.(?:jpg|jpeg|png|webp)$/',$u['profile_image'])) @unlink($directory.'/'.$u['profile_image']);
        }
        q('UPDATE users SET name=?,profile_image=?,bio=? WHERE id=?',[$name,$image,$bio,$u['id']]);
        flash('پروفایل به‌روزرسانی شد.'); redirect('dashboard/profile');
    }
    if ($path==='settings/save') {
        require_admin();
        $key=(string)($_POST['key'] ?? '');
        if (!in_array($key,array_column(SETTINGS_GROUPS,'key'),true)) { flash('تنظیم نامعتبر است.','error'); redirect('dashboard/settings'); }
        $value=trim((string)($_POST['value'] ?? ''));
        if (db()->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql') q('INSERT INTO settings(skey,svalue) VALUES (?,?) ON DUPLICATE KEY UPDATE svalue=?',[$key,$value,$value]);
        else q('INSERT INTO settings(skey,svalue) VALUES (?,?) ON CONFLICT(skey) DO UPDATE SET svalue=?',[$key,$value,$value]);
        flash('تنظیم ذخیره شد.'); redirect('dashboard/settings');
    }
    if ($path==='content/create') {
        require_admin();
        $title=trim((string)($_POST['title'] ?? '')); $kind=trim((string)($_POST['kind'] ?? 'مقاله'));
        if (mb_strlen($title)<3 || mb_strlen($title)>180) { flash('عنوان باید بین ۳ تا ۱۸۰ نویسه باشد.','error'); redirect('dashboard/content'); }
        if (!in_array($kind,['مقاله','صفحه'],true)) $kind='مقاله';
        q('INSERT INTO content_items(title,kind,status) VALUES (?,?,?)',[$title,$kind,'پیش‌نویس']);
        flash('محتوای جدید به‌صورت پیش‌نویس ذخیره شد.'); redirect('dashboard/content');
    }
    if ($path==='content/publish') {
        require_admin();
        $id=filter_var($_POST['id'] ?? '',FILTER_VALIDATE_INT);
        if (!$id) { http_response_code(404); exit; }
        q("UPDATE content_items SET status='منتشرشده' WHERE id=?",[$id]);
        flash('محتوا منتشر شد.'); redirect('dashboard/content');
    }
    if ($path==='announcements/send') {
        require_admin();
        $title=trim((string)($_POST['title'] ?? '')); $body=trim((string)($_POST['body'] ?? ''));
        if (mb_strlen($title)<3 || mb_strlen($title)>255 || mb_strlen($body)<5 || mb_strlen($body)>2000) { flash('عنوان و متن اعلان معتبر وارد کنید.','error'); redirect('dashboard/announcements'); }
        q('INSERT INTO announcements(title,body) VALUES (?,?)',[$title,$body]);
        flash('اعلان برای کاربران ارسال شد.'); redirect('dashboard/announcements');
    }
    if ($path==='admin/seed-demo') {
        require_admin();
        seed_demo_courses();
        foreach (ANNOUNCEMENTS as $a) q('INSERT INTO announcements(title,body) VALUES (?,?)',[$a['title'],$a['body']]);
        foreach (CONTENT_ITEMS as $c) q('INSERT INTO content_items(title,kind,status) VALUES (?,?,?)',[$c['title'],$c['kind'],$c['status']]);
        flash('داده‌های نمونه ایجاد شد.'); redirect('dashboard');
    }
    http_response_code(404); exit('صفحه پیدا نشد.');
}
